<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use InvalidArgumentException;
use Ultra\Postgres\Future;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Sql;
use Ultra\Postgres\Statement;

/**
 * @internal Reserve the native session only while replies are outstanding.
 * @extends Pipeline<array{string, list<mixed>, bool}, Result>
 */
final class NativePipeline extends Pipeline
{
    /** @var array<array-key, Statement|null> The first occurrence runs anonymously. */
    private array $statements = [];
    private PipelineGroup $group;
    private bool $submitting = false;

    /** @param Client|(Closure(): Client) $client */
    public function __construct(
        private readonly Client|Closure $client,
        private readonly int $size,
    ) {
        if ($size < 1) {
            throw new InvalidArgumentException('Pipeline size must be positive.');
        }
    }

    protected function release(): void
    {
        // An automatic limit can drain a group in the middle of submitting the next command.
        if ($this->submitting) {
            return;
        }
        if (isset($this->group)) {
            $this->group->release();
            unset($this->group);
        }
        foreach ($this->statements as $statement) {
            $statement?->release();
        }
        $this->statements = [];
    }

    public function submit(string $sql, array $params, bool $countOnly): Future
    {
        $this->assertAvailable();
        $this->submitting = true;
        try {
            $this->beforeSubmit($this->size);
            $client = $this->client instanceof Client ? $this->client : ($this->client)();
            $this->group ??= $client->pipelineGroup();
            $command = $this->statement($client, $sql, count($params));
            $this->group->submit($command, Sql::parameters($params), $this->synchronize(...));
            return $this->enqueue([$sql, $params, $countOnly], !$this->group->independent);
        } catch (PostgresException $error) {
            throw $error->withQuery($sql, $params);
        } finally {
            $this->submitting = false;
            if ([] === $this->commands) {
                $this->release();
            }
        }
    }

    private function statement(Client $client, string $sql, int $parameters): string|Statement
    {
        if (0 === $parameters || $parameters > 256 || strlen($sql) > 8192) {
            return $sql;
        }
        if (array_key_exists($sql, $this->statements)) {
            return $this->statements[$sql] ??= $client->prepare($sql);
        }
        if (count($this->statements) < 64) {
            $this->statements[$sql] = null;
        }
        return $sql;
    }

    protected function receiveOne(mixed $command): Result|int
    {
        [$sql, $params, $countOnly] = $command;
        try {
            $set = $this->group->receiveOne();
        } catch (PostgresException $error) {
            throw $error->withQuery($sql, $params);
        }
        return $countOnly ? $set->rowCount() : new Result($set);
    }

    protected function receiveTransaction(): void
    {
        try {
            $rows = $this->group->receive();
        } catch (PostgresException $failure) {
            // A rejected BEGIN leaves no transaction for the owner to roll back.
            if ($this->client instanceof Client && !$this->client->isTransactionActive()) {
                $this->managed = false;
            }
            [$sql, $params] = $this->commands[$failure->pipelineIndex ?? -1][0] ?? [null, []];
            $this->error = $failure->withQuery($sql, $params);
            $rows = $this->group->completed;
            $this->group->completed = [];
        }

        foreach ($rows as $index => $set) {
            [[, , $countOnly], $future] = $this->commands[$index];
            $future->resolve($countOnly ? $set->rowCount() : new Result($set));
        }
    }
}
