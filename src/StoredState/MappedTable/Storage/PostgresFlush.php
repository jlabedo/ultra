<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Closure;
use LogicException;
use Ultra\Dbal\Connection;
use Ultra\Dbal\Pipeline;
use Ultra\Dbal\Result;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal Keep all tables in one ordered scope. Only dependent reads need to await a result. */
final class PostgresFlush
{
    private ?Pipeline $active = null;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /** @param Closure(): void $work */
    public function run(Closure $work): void
    {
        $this->connection->pipeline(function (Pipeline $pipeline) use ($work): void {
            $this->active = $pipeline;
            try {
                $work();
            } finally {
                $this->active = null;
            }
        });
    }

    /** @param list<mixed> $params */
    public function lock(string $sql, array $params): void
    {
        $this->pipeline()->query($sql, $params);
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
        $pipeline = $this->pipeline();
        $affected = $pipeline->execute($sql, $params);
        if (null !== $expected) {
            $affected->then(static function (int $count) use ($expected, $conflict, $pipeline): void {
                if ($count !== $expected) {
                    throw new ConcurrencyException($conflict($count), previous: $pipeline->error);
                }
            });
        }
    }

    private function pipeline(): Pipeline
    {
        return $this->active ?? throw new LogicException('A mapped write requires an active flush.');
    }

    /** @param list<mixed> $params */
    public function query(string $sql, array $params): Result
    {
        return null === $this->active
            ? $this->connection->query($sql, $params)
            : $this->active->query($sql, $params)->await();
    }
}
