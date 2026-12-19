<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use LogicException;
use Throwable;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Pipeline as Contract;
use Ultra\Dbal\Sql;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\Internal\PipelineGroup;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result as Rows;
use Ultra\Postgres\Statement;

/** @internal One reserved transaction, with ordered validation after each ReadyForQuery. */
final class Pipeline implements Contract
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
     * @param callable(Contract): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $failure = null;
        try {
            try {
                $value = $work($this);
            } catch (Throwable $exception) {
                $failure = $exception;
                $value = null;
            }
            // Outstanding commands still need Sync after an application exception.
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

    public function assertAvailable(): void
    {
        if ($this->closed || $this->draining) {
            throw new LogicException('The pipeline is closed or synchronizing.');
        }
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    public function query(string $sql, array $params = []): Future
    {
        return $this->submit($sql, $params, false);
    }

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
            $failure = new DatabaseException($error->sqlState, $sql, $params, $error);
            $this->error = $failure;
            $this->finish();

            throw $failure;
        }
        $this->batch ??= new Batch($this);
        $future = new Pending($this->batch);
        $this->commands[] = [$sql, $params, $future, $countOnly];

        return $future;
    }

    public function synchronize(): void
    {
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
                $this->error = new DatabaseException($failure->sqlState, $sql, $params, $failure);
                $rows = $this->group->completed;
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
        if (null !== $this->batch) {
            $this->batch->failure = $this->error;
            $this->batch->pipeline = null;
            $this->batch = null;
        }
        $this->commands = [];
    }
}
