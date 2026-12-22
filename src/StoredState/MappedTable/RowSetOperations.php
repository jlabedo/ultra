<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BatchedRowUpdate;
use Ultra\MappedTable\Buffer\BufferedMembership;
use Ultra\MappedTable\Buffer\OptimisticRowUpdate;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/**
 * @internal Shared addressing, buffered reads and coordination.
 *
 * @template T of BatchedRowUpdate|OptimisticRowUpdate
 */
trait RowSetOperations
{
    /** @var array<string, T> */
    private array $updates = [];

    /** @var array<string, string>|null Unscoped key to the last write candidate on scoped tables. */
    private ?array $scopedWriters;

    private bool $coordinated = false;

    private int $generation = 0;

    /** @var array<string, BufferedMembership> */
    private array $memberships = [];

    /**
     * @internal Create row sets through the common adapter.
     */
    public function __construct(
        private readonly MappedTableAdapter $adapter,
        private readonly MappedRowSetMetadata $mapping,
    ) {
        $this->scopedWriters = [] === $mapping->scopeColumns ? null : [];
    }

    /** @param iterable<MappedRow> $rows */
    abstract private function reconcile(?MappedKey $owner, iterable $rows): void;

    /**
     * @param T|null $update
     * @param array<string, mixed>|false $stored False indicates no stored row.
     * @param list<string> $projection
     * @return array<string, mixed>|null
     */
    private function overlayRow(
        MappedKey $key,
        array|false $stored,
        BatchedRowUpdate|OptimisticRowUpdate|null $update,
        array $projection,
    ): ?array {
        $writes = true === $update?->writes();
        if (false === $stored && (!$writes || true === $update?->updatesIfPresent())) {
            return null;
        }

        if (null !== $update && $writes) {
            return $update->project($stored, $projection);
        }

        $known = $key->values + $stored;
        $values = [];
        foreach ($projection as $column) {
            if (!array_key_exists($column, $known)) {
                continue;
            }
            $values[$column] = $known[$column];
        }
        return $values;
    }

    /** @internal Receives a canonical row fingerprint. */
    public function hasPendingDeletion(string $fingerprint): bool
    {
        $update = $this->updates[$fingerprint] ?? null;

        return $update?->isDeleted() ?? false;
    }

    private function claimWrite(MappedKey $key, string $fingerprint): void
    {
        if (($this->updates[$fingerprint] ?? null)?->hasWriteIntent()) {
            return;
        }

        $unscoped = $this->mapping->withoutScope($key)->fingerprint();
        $previous = $this->scopedWriters[$unscoped] ?? null;
        // An insertion can be cancelled and reconciliation can discard an earlier write.
        if (
            null !== $previous
            && $previous !== $fingerprint
            && ($this->updates[$previous] ?? null)?->hasWriteIntent()
        ) {
            throw new ConcurrencyException(sprintf(
                'Conflicting scopes for the same mapped key in "%s".',
                $this->mapping->table,
            ));
        }
        $this->scopedWriters[$unscoped] = $fingerprint;
    }

    /**
     * Read known keys as a group without registering expectations, returning one result per key in input order.
     *
     * @param iterable<mixed> $keys
     * @param array<string, mixed> $scope
     * @param list<string>|null $columns
     * @return list<array<string, mixed>|null>
     */
    public function getMany(iterable $keys, ?array $columns = null, array $scope = []): array
    {
        return $this->readMany($keys, $columns, scope: $scope);
    }

    /**
     * @param iterable<mixed> $keys
     * @param array<string, mixed> $scope
     * @param list<string>|null $columns
     * @param (\Closure(MappedKey, ?array<string, mixed>): void)|null $onRow
     * @return list<array<string, mixed>|null>
     */
    private function readMany(iterable $keys, ?array $columns, ?\Closure $onRow = null, array $scope = []): array
    {
        $order = [];
        $requested = [];
        $normalizedScope = null;
        foreach ($keys as $key) {
            $key = [] === $scope
                ? $this->normalizeKey($key)
                : $this->scopedKey($key, $normalizedScope ??= $this->mapping->scope($scope));
            $fingerprint = $key->fingerprint();
            $order[] = $fingerprint;
            $requested[$fingerprint] ??= isset($this->updates[$fingerprint]) ? $this->updates[$fingerprint]->key : $key;
        }
        if ([] === $requested) {
            return [];
        }

        $projection = [] === $columns
            ? $this->mapping->keyColumns
            : $this->selectedColumns($columns, includeKeys: true);
        $toRead = [];
        $hidden = [];
        $needsProjection = false;
        $dependencies = [];
        foreach ($requested as $fingerprint => $key) {
            $pending = $this->updates[$fingerprint] ?? null;
            if (!$this->isVisible($key, $pending)) {
                $hidden[$fingerprint] = true;
                continue;
            }
            $sources = null === $pending ? [] : $pending->readDependencies($projection);
            if (null === $sources) {
                continue;
            }
            $toRead[$fingerprint] = $key;
            // A batched update reports all original inputs. Other rows need the requested columns too.
            if (!$pending instanceof BatchedRowUpdate) {
                $needsProjection = true;
            }
            $dependencies += $sources;
        }
        $stored = [] === $toRead
            ? []
            : $this->adapter->rowsByKeys(
                $this->mapping->table,
                $toRead,
                $this->withDependencies($needsProjection ? $projection : [], $dependencies),
            );
        $results = [];
        foreach ($requested as $fingerprint => $key) {
            $pending = $this->updates[$fingerprint] ?? null;
            $row = isset($hidden[$fingerprint])
                ? null
                : $this->overlayRow($key, $stored[$fingerprint] ?? false, $pending, $projection);
            $results[$fingerprint] = $row;
            if (null !== $onRow) {
                $onRow($key, $row);
            }
        }

        if (count($order) === count($results)) {
            return array_values($results);
        }

        // Two occurrences of the same key must not share mutable JSON objects.
        $ordered = [];
        $seen = [];
        foreach ($order as $id) {
            $row = $results[$id];
            $ordered[] = null !== $row && isset($seen[$id]) ? $this->mapping->copyValues($row) : $row;
            $seen[$id] = true;
        }

        return $ordered;
    }

    /** @param iterable<MappedRow> $rows */
    public function reconcileRows(iterable $rows): void
    {
        $this->assertWholeTableMembership();
        $this->reconcile(null, $rows);
    }

    /**
     * @param MappedKey|array<string, mixed> $owner
     * @param iterable<MappedRow> $rows
     */
    public function reconcileForOwner(MappedKey|array $owner, iterable $rows): void
    {
        $this->reconcile($this->normalizeOwner($owner), $rows);
    }

    /**
     * @internal
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    private function readKey(MappedKey $key, int $generation, ?array $columns): ?array
    {
        $this->assertHandleGeneration($generation);
        $projection = [] === $columns
            ? $this->mapping->keyColumns
            : $this->selectedColumns($columns, includeKeys: true);
        $fingerprint = $key->fingerprint();
        $update = $this->updates[$fingerprint] ?? null;
        $row = null;
        if ($this->isVisible($key, $update)) {
            $dependencies = null === $update ? [] : $update->readDependencies($projection);
            $stored = null === $dependencies
                ? false
                : $this->adapter->row(
                    $this->mapping->table,
                    $key,
                    $this->withDependencies($update instanceof BatchedRowUpdate ? [] : $projection, $dependencies),
                );
            $row = $this->overlayRow($key, $stored, $update, $projection);
        }
        return $row;
    }

    /**
     * Reads the owner's visible rows. Omit the projection or pass null for all mapped columns.
     * An empty projection returns complete keys with empty column maps.
     *
     * @param MappedKey|array<string, mixed> $owner
     * @param list<string>|null $columns
     * @return list<MappedRow>
     */
    public function rowsForOwner(MappedKey|array $owner, ?array $columns = null): array
    {
        return $this->readOwnerRows($this->normalizeOwner($owner), $columns);
    }

    /**
     * @param list<string>|null $columns
     * @return list<MappedRow>
     */
    private function readOwnerRows(MappedKey $owner, ?array $columns): array
    {
        $projection = $this->selectedColumns($columns);
        $rows = [];
        foreach ($this->storedOwnerRows($owner, $projection) as $row) {
            $storedKey = $this->mapping->key($row->key);
            $fingerprint = $storedKey->fingerprint();
            $update = $this->updates[$fingerprint] ?? null;
            if (!$this->isVisible($storedKey, $update)) {
                continue;
            }

            $key = true === $update?->writes() ? $update->key : $storedKey;
            $view = $this->overlayRow($key, $row->columns, $update, $projection);
            assert(null !== $view, 'A visible stored row remains present.');
            $rows[$fingerprint] = new MappedRow($key, $view);
        }

        foreach ($this->updatesForOwner($owner) as $fingerprint => $update) {
            if (isset($rows[$fingerprint]) || !$this->isVisible($update->key, $update)) {
                continue;
            }

            $view = $this->overlayRow($update->key, false, $update, $projection);
            if (null !== $view) {
                $rows[$fingerprint] = new MappedRow($update->key, $view);
            }
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /** @return iterable<string, T> */
    private function updatesForOwner(MappedKey $owner): iterable
    {
        foreach ($this->updates as $id => $update) {
            if (!$this->belongsTo($update->key, $owner)) {
                continue;
            }

            yield $id => $update;
        }
    }

    /**
     * @param list<string> $projection
     * @return list<MappedRow>
     */
    private function storedOwnerRows(MappedKey $owner, array $projection): array
    {
        if ($this->canReadOwnerFromBuffer($owner, $projection)) {
            return [];
        }

        $selected = [] === $projection ? $this->mapping->keyColumns : $projection;
        return $this->adapter->rows($this->mapping->table, $selected, $owner);
    }

    /** @param list<string> $projection */
    private function canReadOwnerFromBuffer(MappedKey $owner, array $projection): bool
    {
        if (!isset($this->memberships[$owner->fingerprint()]->reconciled)) {
            return false;
        }

        // Reconciliation buffers every retained key. Later writes can change both membership and values.
        foreach ($this->updatesForOwner($owner) as $update) {
            if (!$this->isVisible($update->key, $update)) {
                continue;
            }
            if (!$update->covers($projection)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $projection
     * @param array<string, true> $dependencies
     * @return list<string>
     */
    private function withDependencies(array $projection, array $dependencies): array
    {
        if ([] === $projection) {
            // An update may determine every projected value but still need proof the row exists.
            return [] === $dependencies ? [$this->mapping->unscopedKey[0]] : array_keys($dependencies);
        }
        return (
            [] === $dependencies ? $projection : [...$projection, ...array_diff(array_keys($dependencies), $projection)]
        );
    }

    /** @internal */
    public function mappingForCoordination(): MappedRowSetMetadata
    {
        return $this->mapping;
    }

    /** @internal */
    public function assertCanEnroll(MappedTableAdapter $adapter): void
    {
        if ($this->coordinated) {
            throw new \LogicException('This mapped row set already has a flush coordinator.');
        }
        if ($this->adapter !== $adapter) {
            throw new \LogicException('Coordinated row sets must be bound to the same mapped table adapter.');
        }
    }

    /** @internal */
    public function enrollInCoordinator(): void
    {
        $this->coordinated = true;
    }

    /** @internal Local state can outlive a cancelled write until flush or clear. */
    public function hasBufferedState(): bool
    {
        return [] !== $this->updates || [] !== $this->memberships;
    }

    public function clear(): void
    {
        ++$this->generation;
        $this->updates = [];
        if (null !== $this->scopedWriters) {
            $this->scopedWriters = [];
        }
        $this->memberships = [];
    }

    private function assertWholeTableMembership(): void
    {
        if ([] !== $this->mapping->scopeColumns) {
            throw new \LogicException('Whole-table membership is unavailable on scoped tables.');
        }
        if ([] !== $this->mapping->ownerColumns) {
            throw new \LogicException('Row sets with owner columns require membership operations by owner.');
        }
    }

    private function assertHandleGeneration(int $generation): void
    {
        if ($generation !== $this->generation) {
            throw new \LogicException('Obtain a new row handle after flushing or clearing the buffer.');
        }
    }

    /** @param MappedKey|array<string, mixed> $owner */
    private function normalizeOwner(MappedKey|array $owner): MappedKey
    {
        return $this->mapping->owner($owner);
    }

    private function membership(?MappedKey $owner): BufferedMembership
    {
        return $this->memberships[$owner?->fingerprint() ?? ''] ??= new BufferedMembership($owner);
    }

    private function membershipFor(MappedKey $key): ?BufferedMembership
    {
        return $this->memberships[$this->membershipIdForRow($key)] ?? null;
    }

    private function membershipIdForRow(MappedKey $key): string
    {
        $mapping = $this->mapping;

        return [] === $mapping->ownerColumns ? '' : $mapping->ownerKey($key)->fingerprint();
    }

    private function isVisible(MappedKey $key, BatchedRowUpdate|OptimisticRowUpdate|null $update): bool
    {
        if (true === $update?->isDeleted()) {
            return false;
        }
        if ([] === $this->memberships || true === $update?->hasWriteIntent()) {
            return true;
        }

        $reconciled = $this->membershipFor($key)?->reconciled;

        return null === $reconciled || isset($reconciled[$key->fingerprint()]);
    }

    private function belongsTo(MappedKey $key, ?MappedKey $owner): bool
    {
        return null === $owner || $key->matches($owner);
    }

    /**
     * @param list<string>|null $columns
     * @return list<string>
     */
    private function selectedColumns(?array $columns, bool $includeKeys = false): array
    {
        if (null === $columns) {
            return $includeKeys ? $this->mapping->columnNames : $this->mapping->nonKeyColumns;
        }

        foreach ($columns as $column) {
            $this->mapping->column($column);
        }

        return $columns;
    }

    private function scopedKey(mixed $key, MappedKey $scope): MappedKey
    {
        $columns = $this->mapping->unscopedKey;
        $values = $key instanceof MappedKey ? $key->values : $key;
        if (!is_array($values)) {
            $values = [$columns[0] => $values];
        }
        if (count($values) !== count($columns)) {
            throw new \InvalidArgumentException('Mapped key columns must match the declared unscoped key.');
        }
        $normalized = $scope->values;
        foreach ($columns as $column) {
            if (!array_key_exists($column, $values)) {
                throw new \InvalidArgumentException(sprintf('Missing mapped key column "%s".', $column));
            }
            $normalized[$column] = $this->mapping->keyValue($column, $values[$column]);
        }

        return new MappedKey($normalized);
    }

    private function normalizeKey(mixed $key): MappedKey
    {
        if ($key instanceof MappedKey || is_array($key)) {
            return $this->mapping->key($key);
        }
        $keyColumns = $this->mapping->keyColumns;
        if (1 !== count($keyColumns)) {
            throw new \InvalidArgumentException(sprintf('Use a MappedKey or an associative array to address row-set key columns [%s].', implode(
                ', ',
                $keyColumns,
            )));
        }

        $column = $keyColumns[0];

        return new MappedKey([$column => $this->mapping->keyValue($column, $key)]);
    }
}
