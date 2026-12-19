<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Closure;
use LogicException;
use Ultra\Dbal\Connection;
use Ultra\Dbal\Result;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal Keep all tables in one ordered scope. Only dependent reads need to await a result. */
final class PostgresFlush
{
    private bool $active = false;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /** @param Closure(): void $work */
    public function run(Closure $work): void
    {
        $this->active = true;
        try {
            $work();
        } catch (\Throwable $failure) {
            // Release the session before an external transaction owner rolls back.
            try {
                $this->connection->synchronize();
            } catch (\Throwable) {
                throw $failure;
            }
            throw $failure;
        } finally {
            $this->active = false;
        }
        $this->connection->synchronize();
    }

    /** @param list<mixed> $params */
    public function lock(string $sql, array $params): void
    {
        $this->writer()->query($sql, $params);
    }

    /**
     * @param list<mixed> $params
     * @param (Closure(int): string)|null $conflict Message for an unexpected affected row count.
     */
    public function statement(string $sql, array $params, ?int $expected = null, ?Closure $conflict = null): void
    {
        if (null !== $expected && null === $conflict) {
            throw new LogicException('A checked statement requires a conflict message.');
        }
        $connection = $this->writer();
        $affected = $connection->execute($sql, $params);
        if (null !== $expected) {
            $affected->then(static function (int $count) use ($expected, $conflict, $connection): void {
                if ($count !== $expected) {
                    throw new ConcurrencyException($conflict($count), previous: $connection->pipelineError);
                }
            });
        }
    }

    private function writer(): Connection
    {
        if (!$this->active) {
            throw new LogicException('A mapped write requires an active flush.');
        }
        return $this->connection;
    }

    /** @param list<mixed> $params */
    public function query(string $sql, array $params): Result
    {
        return $this->connection->query($sql, $params)->await();
    }
}
