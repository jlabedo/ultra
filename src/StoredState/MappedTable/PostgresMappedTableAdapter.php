<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\MappedTable\Storage\PostgresRowSetStorage;

final class PostgresMappedTableAdapter extends MappedTableAdapter
{
    private const int MAX_GUARD_LOCK_BATCH_SIZE = 1000;

    /** @param array<string, MappedTablePolicy> $tablePolicies */
    public function __construct(
        private readonly Connection $connection,
        private readonly array $tablePolicies = [],
    ) {}

    public function assertActiveTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Mapped table flush requires an active transaction.');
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

    /**
     * @param array<string, RowSetUpdatePlan> $plans
     * @return array<string, RowSetUpdatePlan>
     */
    protected function checkOrder(array $plans): array
    {
        ksort($plans, SORT_STRING);

        return $plans;
    }

    /** @internal */
    public function createCompiled(MappedRowSetMetadata $mapping, PostgresRowSetSql $sql): MappedRowSet
    {
        return $this->bind(
            $mapping,
            new PostgresRowSetStorage(
                $this->connection,
                $mapping->table,
                $mapping->keyColumns,
                $sql,
                $mapping,
                policy: $this->tablePolicies[$mapping->table] ?? new MappedTablePolicy(),
            ),
        );
    }
}
