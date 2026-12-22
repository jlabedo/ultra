<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\MappedTable\Storage\RowSetStorage;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** Binds tables to one storage resource and applies an entire mapped-table flush. */
abstract class MappedTableAdapter
{
    /** @var array<string, RowSetStorage> */
    private array $tables = [];

    /**
     * Compile a definition once and return a factory for fresh row buffers.
     *
     * @return \Closure(): (BatchedRowSet|OptimisticRowSet)
     */
    final public function compileRowSet(TableDefinition $table, ?SchemaDefinition $schema = null): \Closure
    {
        // PHP accepts extra positional arguments. Never drop a caller's scope silently.
        if (func_num_args() > 2) {
            throw new \ArgumentCountError(
                'Declare singleWriter and scope on the table with BatchedRowMapping or OptimisticRowMapping.',
            );
        }
        $mapping = MappedRowSetCompiler::compile($table, $schema);

        $adapter = $this;
        if ($adapter instanceof PostgresMappedTableAdapter) {
            $sql = PostgresRowSetSql::compile($mapping);

            return static fn(): BatchedRowSet|OptimisticRowSet => $adapter->createCompiled($mapping, $sql);
        }

        return fn(): BatchedRowSet|OptimisticRowSet => $this->createDefined($mapping);
    }

    /** @internal Bind compiled row-set metadata. */
    abstract public function createDefined(MappedRowSetMetadata $mapping): BatchedRowSet|OptimisticRowSet;

    /** @internal Require a transaction on the storage used by this adapter. */
    abstract public function assertActiveTransaction(): void;

    /** @internal Called after assertActiveTransaction(), before replaying queries and applying row plans. */
    abstract public function acquireGuardLock(string $namespace, string $key, GuardLockMode $mode): void;

    /**
     * @internal Acquire the guards in request order before replaying queries.
     * @param list<array{namespace: string, key: string, mode: GuardLockMode}> $locks
     */
    public function acquireGuardLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            $this->acquireGuardLock($lock['namespace'], $lock['key'], $lock['mode']);
        }
    }

    /**
     * @internal
     * @param list<string> $columns
     * @return array<string, mixed>|false
     */
    final public function row(string $table, MappedKey $key, array $columns): array|false
    {
        return $this->tables[$table]->row($key, $columns);
    }

    /**
     * @internal
     * @param non-empty-array<string, MappedKey> $keys
     * @param list<string> $columns
     * @return array<string, array<string, mixed>>
     */
    final public function rowsByKeys(string $table, array $keys, array $columns): array
    {
        return $this->tables[$table]->rowsByKeys($keys, $columns);
    }

    /**
     * @internal
     * @param list<string> $columns
     * @return list<MappedRow>
     */
    final public function rows(string $table, array $columns, ?MappedKey $owner): array
    {
        return $this->tables[$table]->rows($columns, $owner);
    }

    /**
     * @internal Called by the unit of work after it verifies the active transaction.
     * @param array<string, RowSetUpdatePlan> $plans Plans by physical table, parents before children.
     */
    public function flush(array $plans): void
    {
        foreach ($plans as $table => $plan) {
            $this->tables[$table]->check($plan);
        }

        $starts = [];
        foreach (array_reverse($plans, preserve_keys: true) as $table => $plan) {
            $storage = $this->tables[$table];
            if (null !== $plan->ordered) {
                // Only a prefix of removals can run child-first without reordering this table.
                $end = 0;
                foreach ($plan->ordered as $step) {
                    if ($step instanceof RowUpdatePlan && RowUpdatePlan::MODE_DELETE !== $step->mode) {
                        break;
                    }
                    ++$end;
                }
                $this->replay($storage, $plan->ordered, 0, $end);
                $starts[$table] = $end;
                continue;
            }
            $storage->writeRows(array_values(array_filter(
                $plan->rowUpdates,
                static fn(RowUpdatePlan $row): bool => RowUpdatePlan::MODE_DELETE === $row->mode,
            )));
            $storage->deleteExcludedRows($plan);
        }

        foreach ($plans as $table => $plan) {
            if (null !== $plan->ordered) {
                if (0 === $starts[$table] && [] === $plan->memberships) {
                    $this->tables[$table]->writeRows($plan->rowUpdates);
                } else {
                    $this->replay($this->tables[$table], $plan->ordered, $starts[$table], count($plan->ordered));
                }
                continue;
            }
            $this->tables[$table]->writeRows(array_values(array_filter(
                $plan->rowUpdates,
                static fn(RowUpdatePlan $row): bool => $row->writes() && RowUpdatePlan::MODE_DELETE !== $row->mode,
            )));
        }
    }

    /** @param list<RowUpdatePlan|RowMembershipPlan> $steps */
    private function replay(RowSetStorage $storage, array $steps, int $start, int $end): void
    {
        while ($start < $end) {
            $step = $steps[$start++];
            if ($step instanceof RowMembershipPlan) {
                $cleanups = [$step];
                while ($start < $end && $steps[$start] instanceof RowMembershipPlan) {
                    $cleanups[] = $steps[$start++];
                }
                $storage->deleteExcludedRows(new RowSetUpdatePlan([], $cleanups));
                continue;
            }

            $writes = [$step];
            while ($start < $end && $steps[$start] instanceof RowUpdatePlan) {
                $writes[] = $steps[$start++];
            }
            $storage->writeRows($writes);
        }
    }

    final protected function bind(
        MappedRowSetMetadata $mapping,
        RowSetStorage $storage,
        bool $sortPlans = true,
    ): BatchedRowSet|OptimisticRowSet {
        if ($mapping->keyColumns !== $storage->keyColumns()) {
            throw new \InvalidArgumentException('A defined row set must use its declared key.');
        }
        $table = $mapping->table;
        // Fresh buffers may reuse an equivalent immutable table configuration.
        // @mago-expect linter:identity-comparison
        if (isset($this->tables[$table]) && $this->tables[$table] != $storage) {
            throw new \LogicException(sprintf(
                'Mapped table "%s" is already bound with a different configuration.',
                $table,
            ));
        }
        $this->tables[$table] ??= $storage;

        return $mapping->writeMode->isOptimistic()
            ? new OptimisticRowSet($this, $mapping, $sortPlans)
            : new BatchedRowSet($this, $mapping, $sortPlans);
    }
}
