<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/**
 * In-memory backing store for `InMemoryMappedTableAdapter`.
 *
 * Row positions stay stable across deletes. Indexes are built on demand for
 * each set of lookup columns and discarded when a snapshot is restored.
 */
final class InMemoryRowDatabase implements TransactionManager
{
    use ManagesTransactions;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $tables = [];

    /** @var array<string, array<string, InMemoryRowIndex>> */
    private array $indexes = [];

    /** @var list<array{tables: array<string, array<int, array<string, mixed>>>, rollbackOnly: bool}> */
    private array $transactionSnapshots = [];

    public function __clone(): void
    {
        $this->indexes = [];
    }

    /**
     * Idempotent insert by id (used to seed tests). If a row with the same
     * `$idColumn` value already exists in the table it is replaced.
     *
     * @param array<string, mixed> $row
     */
    public function seedRow(string $tableName, string $idColumn, array $row): void
    {
        if (!array_key_exists($idColumn, $row)) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot seed table "%s" without id column "%s".',
                $tableName,
                $idColumn,
            ));
        }

        $id = $row[$idColumn];
        if (is_int($id) || is_string($id)) {
            $this->deleteRow($tableName, $idColumn, $id);
        } else {
            foreach ($this->tables[$tableName] ?? [] as $position => $existing) {
                if (($existing[$idColumn] ?? null) !== $id) {
                    continue;
                }
                $this->removeAt($tableName, $position);
            }
        }
        $this->insert($tableName, $row);
    }

    public function beginTransaction(): void
    {
        $this->transactionSnapshots[] = ['tables' => $this->tables, 'rollbackOnly' => false];
    }

    public function setRollbackOnly(): void
    {
        $active = array_key_last($this->transactionSnapshots) ?? throw new \LogicException('No active transaction.');
        $this->transactionSnapshots[$active]['rollbackOnly'] = true;
    }

    public function commit(): void
    {
        $active = array_key_last($this->transactionSnapshots);
        if (null === $active) {
            throw new \LogicException('Cannot commit because no transaction is active.');
        }
        if ($this->transactionSnapshots[$active]['rollbackOnly']) {
            throw new \RuntimeException('The row database transaction was marked rollback-only.');
        }

        array_pop($this->transactionSnapshots);
    }

    public function rollBack(): void
    {
        $snapshot = array_pop($this->transactionSnapshots);
        if (null === $snapshot) {
            throw new \LogicException('Cannot roll back because no transaction is active.');
        }

        $this->tables = $snapshot['tables'];
        $this->indexes = [];
    }

    public function isTransactionActive(): bool
    {
        return [] !== $this->transactionSnapshots;
    }

    // --- row-set view (one row per id) -----------------------------------------

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>|false
     */
    public function rowByKey(string $tableName, MappedKey $key, array $columns = []): array|false
    {
        $position = array_key_first($this->matching($tableName, $key->values));

        return null === $position ? false : self::project($this->tables[$tableName][$position], $columns);
    }

    /**
     * @internal
     * @param non-empty-array<string, MappedKey> $keys
     * @param list<string> $columns
     * @return array<string, array<string, mixed>>
     */
    public function rowsForKeys(string $tableName, array $keys, array $columns): array
    {
        $rows = [];
        foreach ($keys as $fingerprint => $key) {
            $row = $this->rowByKey($tableName, $key, $columns);
            if (false !== $row) {
                $rows[$fingerprint] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $keyColumns
     * @param list<string> $columns
     *
     * @return list<MappedRow>
     */
    public function rowsByKey(
        string $tableName,
        array $keyColumns,
        array $columns = [],
        ?MappedKey $scope = null,
    ): array {
        $rows = [];
        $keys = [] === $columns ? array_fill_keys($keyColumns, true) : [];
        foreach ($this->keysInScope($tableName, $keyColumns, $scope) as $position => $key) {
            $row = $this->tables[$tableName][$position];
            $projectedColumns = [] === $columns ? array_diff_key($row, $keys) : self::project($row, $columns);
            $rows[] = new MappedRow($key, $projectedColumns);
        }

        if (count($rows) < 2) {
            return $rows;
        }

        // Compute each sort key once. Partial keys may identify more than one row.
        $order = array_map(static fn(MappedRow $row): string => $row->key->fingerprint(), $rows);
        asort($order, SORT_STRING);

        return array_map(static fn(int $position): MappedRow => $rows[$position], array_keys($order));
    }

    /**
     * @internal Remove unlisted rows without materializing and sorting their values.
     * @param list<string> $keyColumns
     * @param array<string, true> $retained Key fingerprints.
     */
    public function deleteRowsOutside(string $tableName, array $keyColumns, ?MappedKey $scope, array $retained): void
    {
        $remove = [];
        foreach ($this->keysInScope($tableName, $keyColumns, $scope) as $position => $key) {
            if (isset($retained[$key->fingerprint()])) {
                continue;
            }
            $remove[] = $position;
        }

        foreach ($remove as $position) {
            $this->removeAt($tableName, $position);
        }
    }

    /**
     * @param list<string> $keyColumns
     * @return \Generator<int, MappedKey>
     */
    private function keysInScope(string $tableName, array $keyColumns, ?MappedKey $scope): \Generator
    {
        $positions = null === $scope ? $this->tables[$tableName] ?? [] : $this->matching($tableName, $scope->values);
        foreach ($positions as $position => $_) {
            $row = $this->tables[$tableName][$position];
            $keyValues = [];
            foreach ($keyColumns as $column) {
                $value = $row[$column] ?? null;
                if (!is_int($value) && !is_string($value)) {
                    throw new \LogicException(sprintf(
                        'Table "%s" row has no scalar key column "%s".',
                        $tableName,
                        $column,
                    ));
                }
                $keyValues[$column] = $value;
            }

            yield $position => new MappedKey($keyValues);
        }
    }

    /** @param array<string, mixed> $columns */
    public function writeRowByKey(string $tableName, MappedKey $key, array $columns): void
    {
        $this->deleteRowByKey($tableName, $key);
        $this->insertRowByKey($tableName, $key, $columns);
    }

    /**
     * @internal The adapter has already checked that the key is absent.
     * @param array<string, mixed> $columns
     */
    public function insertRowByKey(string $tableName, MappedKey $key, array $columns): void
    {
        $this->insert($tableName, [...$key->values, ...$columns]);
    }

    public function deleteRowByKey(string $tableName, MappedKey $key): void
    {
        foreach ($this->matching($tableName, $key->values) as $position => $_) {
            $this->removeAt($tableName, $position);
        }
    }

    /**
     * @param list<string>              $columns
     * @param array<string, int|string> $scopeColumns
     *
     * @return array<string, mixed>|false
     */
    public function row(
        string $tableName,
        string $idColumn,
        int|string $id,
        array $columns = [],
        array $scopeColumns = [],
    ): array|false {
        $predicate = [...$scopeColumns, $idColumn => $id];
        $position = array_key_first($this->matching($tableName, $predicate));

        return null === $position ? false : self::project($this->tables[$tableName][$position], $columns);
    }

    /**
     * @param list<string>              $columns
     * @param array<string, int|string> $scopeColumns
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(string $tableName, string $idColumn, array $columns = [], array $scopeColumns = []): array
    {
        $keyed = [];
        foreach ($this->tables[$tableName] ?? [] as $row) {
            if (!self::rowMatches($row, $scopeColumns)) {
                continue;
            }
            $key = (string) ($row[$idColumn] ?? '');
            $keyed[$key] = self::project($row, $columns);
        }

        ksort($keyed, SORT_STRING);

        return $keyed;
    }

    /**
     * Upsert a row keyed by `$idColumn` within the optional `$scopeColumns`.
     *
     * @param array<string, mixed>      $row
     * @param array<string, int|string> $scopeColumns
     */
    public function writeRow(string $tableName, string $idColumn, array $row, array $scopeColumns = []): void
    {
        if (!array_key_exists($idColumn, $row)) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot write table "%s" row without id column "%s".',
                $tableName,
                $idColumn,
            ));
        }

        $id = $row[$idColumn];
        assert(is_int($id) || is_string($id), 'Validated rows have an integer or string identifier.');
        $this->deleteRow($tableName, $idColumn, $id, $scopeColumns);
        $this->insert($tableName, $row);
    }

    /**
     * @param array<string, int|string> $scopeColumns
     */
    public function deleteRow(string $tableName, string $idColumn, int|string $id, array $scopeColumns = []): void
    {
        $predicate = [...$scopeColumns, $idColumn => $id];
        foreach ($this->matching($tableName, $predicate) as $position => $_) {
            $this->removeAt($tableName, $position);
        }
    }

    // --- shared internals ------------------------------------------------------

    /**
     * @param array<array-key, mixed>   $row
     * @param array<array-key, int|string> $predicate
     */
    private static function rowMatches(array $row, array $predicate): bool
    {
        foreach ($predicate as $column => $value) {
            if (!array_key_exists($column, $row) || $row[$column] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     *
     * @return array<string, mixed>
     */
    private static function project(array $row, array $columns): array
    {
        if ([] === $columns) {
            return $row;
        }

        $projected = [];
        foreach ($columns as $column) {
            $projected[$column] = $row[$column] ?? null;
        }

        return $projected;
    }

    /**
     * @param array<string, int|string> $predicate
     * @return array<int, true>
     */
    private function matching(string $tableName, array $predicate): array
    {
        $columns = array_keys($predicate);
        $name = serialize($columns);
        if (!isset($this->indexes[$tableName][$name])) {
            $index = new InMemoryRowIndex($columns);
            foreach ($this->tables[$tableName] ?? [] as $position => $row) {
                $index->add($position, $row);
            }
            $this->indexes[$tableName][$name] = $index;
        }

        return $this->indexes[$tableName][$name]->matching($predicate);
    }

    /** @param array<string, mixed> $row */
    private function insert(string $tableName, array $row): void
    {
        $this->tables[$tableName][] = $row;
        $position = array_key_last($this->tables[$tableName]);
        foreach ($this->indexes[$tableName] ?? [] as $index) {
            $index->add($position, $row);
        }
    }

    private function removeAt(string $tableName, int $position): void
    {
        foreach ($this->indexes[$tableName] ?? [] as $index) {
            $index->remove($position, $this->tables[$tableName][$position]);
        }
        unset($this->tables[$tableName][$position]);
    }
}
