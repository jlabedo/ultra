<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;
use Ultra\Postgres_DBAL\Pipeline;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal Shared by all tables in one adapter. Validate row counts in command order at each synchronization. */
final class PostgresFlush
{
    private const int MAX_BYTES = 1_048_576;
    private const int MAX_TEMPLATES = 64;
    private const int MAX_TEMPLATE_BYTES = 8192;
    private const int MAX_TEMPLATE_PARAMS = 256;

    /** @var array<string, Statement|null> A null entry marks the first use of a template in this flush. */
    private array $statements = [];

    /** @var list<array{string|Statement, list<mixed>}> */
    private array $pending = [];
    /** @var array<int, array{int, \Closure(int): string}> Expected count and conflict message by command index. */
    private array $checks = [];
    private int $bytes = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?Pipeline $pipeline,
        private readonly int $pipelineSize,
    ) {}

    /** @param list<mixed> $params */
    public function lock(string $sql, array $params): void
    {
        if (null === $this->pipeline) {
            $this->connection->executeQuery($sql, $params);

            return;
        }
        $this->statement($sql, $params);
    }

    /**
     * @param list<mixed> $params
     * @param (\Closure(int): string)|null $conflict Message for an unexpected affected row count.
     */
    public function statement(string $sql, array $params, ?int $expected = null, ?\Closure $conflict = null): void
    {
        if (null !== $expected && null === $conflict) {
            throw new \LogicException('A checked statement requires a conflict message.');
        }

        if (null === $this->pipeline) {
            $affected = (int) $this->connection->executeStatement($sql, $params);
            if (null !== $expected && $affected !== $expected) {
                throw new ConcurrencyException($conflict($affected));
            }

            return;
        }

        $this->enqueue($sql, $params);
        if (null !== $expected) {
            $this->checks[count($this->pending) - 1] = [$expected, $conflict];
        }
        if (count($this->pending) >= $this->pipelineSize || $this->bytes >= self::MAX_BYTES) {
            $this->send();
        }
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
        $command =
            [] !== $params && count($params) <= self::MAX_TEMPLATE_PARAMS && strlen($sql) <= self::MAX_TEMPLATE_BYTES
                ? $this->repeatedStatement($sql)
                : $sql;
        $this->pending[] = [$command, $params];
        $this->bytes += $bytes;
    }

    private function repeatedStatement(string $sql): string|Statement
    {
        if (array_key_exists($sql, $this->statements)) {
            assert(null !== $this->pipeline, 'Statement reuse requires a native pipeline.');

            return $this->statements[$sql] ??= $this->pipeline->client()->prepare($sql);
        }

        if (count($this->statements) < self::MAX_TEMPLATES) {
            $this->statements[$sql] = null;
        }

        return $sql;
    }

    private function send(): Result
    {
        assert(null !== $this->pipeline && [] !== $this->pending, 'Only a non-empty native pipeline can be sent.');

        try {
            $results = $this->pipeline->execute($this->pending);
        } catch (DriverException $error) {
            // A later SQL error must not hide an earlier optimistic conflict.
            if ($this->connection->isConnected() && $this->pipeline->client()->inTransaction()) {
                $this->validate(Pipeline::completedRowCounts($error), $error);
            }
            throw $error;
        }

        $this->validate($results);
        $this->discard();

        return $results[count($results) - 1];
    }

    /** @param list<Result>|list<int> $results Only completed commands have results after a SQL error. */
    private function validate(array $results, ?DriverException $error = null): void
    {
        foreach ($this->checks as $index => [$expected, $conflict]) {
            if (null !== $error && !isset($results[$index])) {
                break;
            }
            $result = $results[$index];
            $affected = is_int($result) ? $result : $result->rowCount();
            if ($affected !== $expected) {
                throw new ConcurrencyException($conflict($affected), previous: $error);
            }
        }
    }

    public function synchronize(): void
    {
        if ([] !== $this->pending) {
            $this->send();
        }
    }

    public function reset(): void
    {
        $this->discard();
        foreach ($this->statements as $statement) {
            $statement?->release();
        }
        $this->statements = [];
    }

    private function discard(): void
    {
        $this->pending = [];
        $this->checks = [];
        $this->bytes = 0;
    }
}
