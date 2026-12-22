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

    /** @var array<string, MappedRowSetMetadata> Tables whose owner collections are independent. */
    private array $independentOwners = [];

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
                'Declare the scope on the table with BatchedRowMapping or OptimisticRowMapping.',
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
                if (1 === count($plans)) {
                    // No other table needs child deletions to run before its own writes.
                    $starts[$table] = 0;
                    continue;
                }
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
                $storage = $this->tables[$table];
                $start = $starts[$table];
                if (0 === $start && [] === $plan->memberships) {
                    $storage->writeRows($plan->rowUpdates);
                } elseif (null !== ($grouped = $this->groupCleanups($table, $plan, $start))) {
                    $storage->deleteExcludedRows($grouped);
                    $storage->writeRows($grouped->rowUpdates);
                } else {
                    $this->replay($storage, $plan->ordered, $start, count($plan->ordered));
                }
                continue;
            }
            $this->tables[$table]->writeRows(array_values(array_filter(
                $plan->rowUpdates,
                static fn(RowUpdatePlan $row): bool => $row->writes() && RowUpdatePlan::MODE_DELETE !== $row->mode,
            )));
        }
    }

    /**
     * A cleanup may pass writes to other owners within this phase. Keep the original
     * sequence if a cleanup needs to see a previous write to its own collection.
     */
    private function groupCleanups(string $table, RowSetUpdatePlan $plan, int $start): ?RowSetUpdatePlan
    {
        $mapping = $this->independentOwners[$table] ?? null;
        if (null === $mapping || count($plan->memberships) < 2 || null === $plan->ordered) {
            return null;
        }

        $steps = $plan->ordered;
        $cleanups = [];
        $writes = [];
        $owners = [];
        for ($i = $start, $end = count($steps); $i < $end; ++$i) {
            $step = $steps[$i];
            if ($step instanceof RowUpdatePlan) {
                $owners[$mapping->ownerKey($step->key)->fingerprint()] = true;
                $writes[] = $step;
            } elseif (null === $step->owner || isset($owners[$step->owner->fingerprint()])) {
                return null;
            } else {
                $cleanups[] = $step;
            }
        }

        return new RowSetUpdatePlan($writes, $cleanups);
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

    final protected function bind(MappedRowSetMetadata $mapping, RowSetStorage $storage): BatchedRowSet|OptimisticRowSet
    {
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
        if (StatementGrouping::Independent === $mapping->statementGrouping && [] !== $mapping->ownerColumns) {
            $this->independentOwners[$table] = $mapping;
        }

        return $mapping->writeMode->isOptimistic()
            ? new OptimisticRowSet($this, $mapping)
            : new BatchedRowSet($this, $mapping);
    }
}
