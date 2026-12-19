<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use LogicException;
use Throwable;
use Ultra\Dbal\Future;
use Ultra\Dbal\Result as QueryResult;
use Ultra\Dbal\Sql;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\Internal\PipelineGroup;
use Ultra\Postgres\Internal\RowSet;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result as Rows;
use Ultra\Postgres\Statement;

/** @internal One reserved session, with ordered validation after each ReadyForQuery. */
final class Pipeline
{
    /** @var array<array-key, Statement|null> The first occurrence runs anonymously. */
    private array $statements = [];
    /** @var list<array{string, list<mixed>, Pending<mixed>, bool}> */
    private array $commands = [];
    private ?Batch $batch = null;
    private bool $draining = false;
    private bool $closed = false;
    public private(set) ?Throwable $error = null;
    private Closure $synchronize;

    public function __construct(
        private readonly Client $client,
        private readonly PipelineGroup $group,
        private readonly int $size,
    ) {
        $this->synchronize = $this->synchronize(...);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $failure = null;
        try {
            try {
                $value = $work();
            } catch (Throwable $exception) {
                $failure = $exception;
                $value = null;
            }
            // Even after a failure, drain submitted commands before returning the session.
            try {
                $this->synchronize();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
            if (null !== $failure) {
                throw $failure;
            }

            return $value;
        } finally {
            $this->closed = true;
            unset($this->synchronize);
            foreach ($this->statements as $statement) {
                $statement?->release();
            }
            $this->statements = [];
        }
    }

    /** @param Closure(): void $operation */
    public function control(Closure $operation, bool $rollback): void
    {
        $this->assertOpen();
        try {
            $this->synchronize();
        } catch (Throwable $failure) {
            // A rejected group must not prevent rollback or mask the caller's exception.
            if (!$rollback || $failure !== $this->error) {
                throw $failure;
            }
        }
        $this->draining = true;
        try {
            $this->group->control($operation);
            if ($rollback) {
                $this->error = null;
            }
        } finally {
            $this->draining = false;
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed || $this->draining) {
            throw new LogicException('The pipeline is closed or synchronizing.');
        }
    }

    public function assertAvailable(): void
    {
        $this->assertOpen();
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    /**
     * @param list<mixed> $params
     * @return Future<QueryResult>
     */
    public function query(string $sql, array $params = []): Future
    {
        return $this->submit($sql, $params, false);
    }

    /**
     * @param list<mixed> $params
     * @return Future<int>
     */
    public function execute(string $sql, array $params = []): Future
    {
        return $this->submit($sql, $params, true);
    }

    /**
     * @param list<mixed> $params
     * @return ($countOnly is true ? Future<int> : Future<Result>)
     */
    private function submit(string $sql, array $params, bool $countOnly): Future
    {
        $this->assertAvailable();
        // Wait before the next submission so the final command can still register then().
        if (count($this->commands) >= $this->size) {
            $this->synchronize();
        }
        $command = $sql;
        if ([] !== $params && count($params) <= 256 && strlen($sql) <= 8192) {
            if (array_key_exists($sql, $this->statements)) {
                $this->statements[$sql] ??= $this->client->prepare($sql);
                $command = $this->statements[$sql];
            } elseif (count($this->statements) < 64) {
                $this->statements[$sql] = null;
            }
        }
        try {
            $this->group->submit($command, Sql::parameters($params), $this->synchronize);
        } catch (PostgresException $error) {
            $failure = Connection::failure($error, $sql, $params);
            $this->error = $failure;
            $this->finish();

            throw $failure;
        }
        $future = new Pending($this->group->independent ? new Batch($this) : ($this->batch ??= new Batch($this)));
        $this->commands[] = [$sql, $params, $future, $countOnly];

        return $future;
    }

    public function await(Batch $target): void
    {
        if (!$this->group->independent) {
            $this->synchronize();
            return;
        }
        $this->drain($target);
    }

    private function drain(?Batch $target): void
    {
        $this->assertOpen();
        $this->draining = true;
        try {
            while ([] !== $this->commands) {
                [$sql, $params, $future, $countOnly] = array_shift($this->commands);
                try {
                    $set = $this->receiveOne($sql, $params);
                    $future->resolve($countOnly ? $set->rowCount() : new Result(new Rows($set)));
                } catch (Throwable $failure) {
                    $future->group->failure = $failure;
                    $this->error ??= $failure;
                } finally {
                    $future->group->pipeline = null;
                }
                if ($target === $future->group) {
                    break;
                }
            }
        } finally {
            $this->draining = false;
        }
    }

    /** @param list<mixed> $params */
    private function receiveOne(string $sql, array $params): RowSet
    {
        try {
            return $this->group->receiveOne();
        } catch (PostgresException $error) {
            throw Connection::failure($error, $sql, $params);
        }
    }

    public function synchronize(): void
    {
        if ($this->group->independent) {
            $this->drain(null);
        }
        $this->assertAvailable();
        if (null === $this->batch) {
            return;
        }
        $this->draining = true;
        try {
            try {
                $rows = $this->group->receive();
            } catch (PostgresException $failure) {
                [$sql, $params] = $this->commands[$failure->pipelineIndex ?? -1] ?? [null, []];
                $this->error = Connection::failure($failure, $sql, $params);
                $rows = $this->group->completed;
                $this->group->completed = [];
            }

            foreach ($rows as $index => $set) {
                [, , $future, $countOnly] = $this->commands[$index];
                $future->resolve($countOnly ? $set->rowCount() : new Result(new Rows($set)));
            }
            if (null !== $this->error) {
                throw $this->error;
            }
        } catch (Throwable $failure) {
            $this->error = $failure;

            throw $failure;
        } finally {
            $this->finish();
            $this->draining = false;
        }
    }

    private function finish(): void
    {
        if ($this->group->independent) {
            foreach ($this->commands as [, , $future]) {
                $future->group->failure = $this->error;
                $future->group->pipeline = null;
            }
        }
        if (null !== $this->batch) {
            $this->batch->failure = $this->error;
            $this->batch->pipeline = null;
            $this->batch = null;
        }
        $this->commands = [];
    }
}
