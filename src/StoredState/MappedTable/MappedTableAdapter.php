<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\MappedTable\Storage\PostgresRowSetStorage;
use Ultra\MappedTable\Storage\RowSetStorage;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;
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
     * @return \Closure(): MappedRowSet
     */
    final public function compileRowSet(TableDefinition $table, ?SchemaDefinition $schema = null): \Closure
    {
        // PHP accepts extra positional arguments. Never drop a caller's scope silently.
        if (func_num_args() > 2) {
            throw new \ArgumentCountError('Declare singleWriter and scope on the table with RowMapping.');
        }
        $mapping = MappedRowSetCompiler::compile($table, $schema);

        $adapter = $this;
        if ($adapter instanceof PostgresMappedTableAdapter) {
            $sql = PostgresRowSetSql::compile($mapping);

            return static fn(): MappedRowSet => $adapter->createCompiled($mapping, $sql);
        }

        return fn(): MappedRowSet => $this->createDefined($mapping);
    }

    /** @internal Bind compiled row-set metadata. */
    abstract public function createDefined(MappedRowSetMetadata $mapping): MappedRowSet;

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
     * @return Future<array<string, mixed>|false>
     */
    final public function row(string $table, MappedKey $key, array $columns): Future
    {
        return $this->tables[$table]->row($key, $columns);
    }

    /**
     * @internal
     * @param non-empty-array<string, MappedKey> $keys
     * @param list<string> $columns
     * @return Future<array<string, array<string, mixed>>>
     */
    final public function rowsByKeys(string $table, array $keys, array $columns): Future
    {
        return $this->tables[$table]->rowsByKeys($keys, $columns);
    }

    /**
     * @internal
     * @param non-empty-array<string,MappedKey> $owners
     * @param list<string> $columns
     * @return Future<array<string,list<MappedRow>>>
     */
    final public function rowsForOwners(string $table, array $owners, array $columns): Future
    {
        $storage = $this->tables[$table];
        if ($storage instanceof PostgresRowSetStorage && count($owners) > 1) {
            return $storage->rowsForOwners($owners, $columns);
        }
        if (1 === count($owners)) {
            $id = array_key_first($owners);
            return $storage->rows($columns, $owners[$id])->then(static fn(array $rows): array => [$id => $rows]);
        }
        return Futures::all(array_map(static fn(MappedKey $owner): Future => $storage->rows(
            $columns,
            $owner,
        ), $owners));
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

        foreach (array_reverse($plans, preserve_keys: true) as $table => $plan) {
            $storage = $this->tables[$table];
            $storage->writeRows(array_values(array_filter(
                $plan->rowUpdates,
                static fn(RowUpdatePlan $row): bool => RowUpdatePlan::MODE_DELETE === $row->mode,
            )));
            $storage->deleteExcludedRows($plan);
        }

        foreach ($plans as $table => $plan) {
            $this->tables[$table]->writeRows(array_values(array_filter(
                $plan->rowUpdates,
                static fn(RowUpdatePlan $row): bool => $row->writes() && RowUpdatePlan::MODE_DELETE !== $row->mode,
            )));
        }
    }

    final protected function bind(
        MappedRowSetMetadata $mapping,
        RowSetStorage $storage,
        bool $sortPlans = true,
    ): MappedRowSet {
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

        return new MappedRowSet($this, $mapping, $sortPlans);
    }
}
