<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\Storage\PostgresFlush;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\MappedTable\Storage\PostgresRowSetStorage;
use Ultra\Postgres_DBAL\Pipeline;

final class PostgresMappedTableAdapter extends MappedTableAdapter
{
    public const int DEFAULT_PIPELINE_SIZE = 64;

    private const int MAX_GUARD_LOCK_BATCH_SIZE = 1000;

    private readonly ?Pipeline $pipeline;
    private readonly PostgresFlush $execution;

    public function __construct(
        private readonly Connection $connection,
        bool $pipeline = false,
        int $pipelineSize = self::DEFAULT_PIPELINE_SIZE,
    ) {
        if ($pipelineSize < 1) {
            throw new \InvalidArgumentException('Pipeline size must be positive.');
        }
        if ($pipeline && !class_exists(Pipeline::class)) {
            throw new \LogicException('Install ultra/postgres-dbal to enable pipelining.');
        }
        $this->pipeline = $pipeline ? new Pipeline($connection) : null;
        $this->execution = new PostgresFlush($connection, $this->pipeline, $pipelineSize);
    }

    public function assertActiveTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Mapped table flush requires an active transaction.');
        }
        $this->pipeline?->client();
    }

    public function flush(array $plans): void
    {
        try {
            parent::flush($plans);
            $this->execution->synchronize();
        } finally {
            $this->execution->reset();
        }
    }

    public function acquireGuardLock(string $namespace, string $key, GuardLockMode $mode): void
    {
        $sql = match ($mode) {
            GuardLockMode::SHARED => 'SELECT pg_advisory_xact_lock_shared(hashtext(?), hashtext(?))',
            GuardLockMode::EXCLUSIVE => 'SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))',
        };
        $this->connection->executeQuery($sql, [$namespace, $key]);
    }

    /** @param list<array{namespace: string, key: string, mode: GuardLockMode}> $locks */
    public function acquireGuardLocks(array $locks): void
    {
        if (count($locks) <= 1) {
            parent::acquireGuardLocks($locks);

            return;
        }

        foreach (array_chunk($locks, self::MAX_GUARD_LOCK_BATCH_SIZE) as $batch) {
            $values = [];
            $params = [];
            foreach ($batch as $position => $lock) {
                $values[] = sprintf(
                    '(?, ?, %s, %d)',
                    GuardLockMode::EXCLUSIVE === $lock['mode'] ? 'TRUE' : 'FALSE',
                    $position,
                );
                array_push($params, $lock['namespace'], $lock['key']);
            }
            $sql = <<<'SQL'
                SELECT count(CASE WHEN exclusive_lock
                    THEN pg_advisory_xact_lock(hashtext(lock_namespace), hashtext(lock_key))
                    ELSE pg_advisory_xact_lock_shared(hashtext(lock_namespace), hashtext(lock_key))
                END)
                FROM (
                    SELECT lock_namespace, lock_key, exclusive_lock
                    FROM (VALUES %s) AS requests(lock_namespace, lock_key, exclusive_lock, position)
                    ORDER BY position
                ) AS ordered_requests
                SQL;
            $this->connection->executeQuery(sprintf($sql, implode(', ', $values)), $params);
        }
    }

    public function createDefined(MappedRowSetMetadata $mapping): MappedRowSet
    {
        return $this->createCompiled($mapping, PostgresRowSetSql::compile($mapping));
    }

    /** @internal */
    public function createCompiled(MappedRowSetMetadata $mapping, PostgresRowSetSql $sql): MappedRowSet
    {
        PostgresKey::assertSupported($mapping);

        return $this->bind(
            $mapping,
            new PostgresRowSetStorage(
                $this->connection,
                $this->execution,
                $mapping->table,
                $mapping->keyColumns,
                $sql,
                $mapping,
            ),
            sortPlans: !$mapping->singleWriter,
        );
    }
}
