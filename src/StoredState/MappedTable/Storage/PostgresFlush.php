<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Connection;
use Ultra\Postgres\Result;
use Ultra\Postgres_DBAL\Pipeline;

/**
 * @internal Shared by the tables in one adapter. Only the last command of a pipeline
 * may have a result that PHP needs to validate before the next command runs.
 */
final class PostgresFlush
{
    private const int MAX_COMMANDS = 64;
    private const int MAX_BYTES = 1_048_576;

    /** @var list<array{string, list<mixed>}> */
    private array $pending = [];
    private int $bytes = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?Pipeline $pipeline,
    ) {}

    /** @param list<mixed> $params */
    public function lock(string $sql, array $params): void
    {
        if (null === $this->pipeline) {
            $this->connection->executeQuery($sql, $params);

            return;
        }
        $this->statement($sql, $params, requireCount: false);
    }

    /**
     * @param list<mixed> $params
     * @return ($requireCount is true ? int|numeric-string : int|numeric-string|null)
     */
    public function statement(string $sql, array $params, bool $requireCount = true): int|string|null
    {
        if (null === $this->pipeline || $requireCount && [] === $this->pending) {
            return $this->connection->executeStatement($sql, $params);
        }

        $this->enqueue($sql, $params);
        if ($requireCount) {
            return $this->send()->rowCount();
        }
        if (count($this->pending) >= self::MAX_COMMANDS || $this->bytes >= self::MAX_BYTES) {
            $this->send();
        }

        return null;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAllAssociative(string $sql, array $params): array
    {
        if ([] === $this->pending) {
            return $this->connection->fetchAllAssociative($sql, $params);
        }
        $this->enqueue($sql, $params);

        return $this->send()->fetchAll(Result::FETCH_ASSOC);
    }

    /**
     * @param list<mixed> $params
     * @return list<list<mixed>>
     */
    public function fetchAllNumeric(string $sql, array $params): array
    {
        if ([] === $this->pending) {
            return $this->connection->fetchAllNumeric($sql, $params);
        }
        $this->enqueue($sql, $params);

        return $this->send()->fetchAll(Result::FETCH_NUM);
    }

    /** @param list<mixed> $params */
    public function fetchOne(string $sql, array $params): mixed
    {
        if ([] === $this->pending) {
            return $this->connection->fetchOne($sql, $params);
        }
        $this->enqueue($sql, $params);

        return $this->send()->fetchColumn();
    }

    /** @param list<mixed> $params */
    private function enqueue(string $sql, array $params): void
    {
        $bytes = strlen($sql);
        foreach ($params as $index => $param) {
            // DBAL binds these parameters as strings. Native float encoding uses JSON precision.
            if (is_float($param)) {
                $params[$index] = (string) $param;
            }
            $bytes += 4 + (is_string($param) ? strlen($param) : 24);
        }
        if ([] !== $this->pending && ($this->bytes + $bytes) > self::MAX_BYTES) {
            $this->send();
        }
        $this->pending[] = [$sql, $params];
        $this->bytes += $bytes;
    }

    private function send(): Result
    {
        $queries = $this->pending;
        $this->discard();

        assert(null !== $this->pipeline && [] !== $queries, 'Only a non-empty native pipeline can be sent.');

        return $this->pipeline->execute($queries)[count($queries) - 1];
    }

    public function synchronize(): void
    {
        if ([] !== $this->pending) {
            $this->send();
        }
    }

    public function discard(): void
    {
        $this->pending = [];
        $this->bytes = 0;
    }
}
