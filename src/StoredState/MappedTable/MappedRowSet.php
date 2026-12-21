<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BufferedMembership;
use Ultra\MappedTable\Buffer\BufferedRowUpdate;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/**
 * Logical row set that buffers conditional row changes for MappedTableUnitOfWork.
 *
 * @phpstan-type RowView array{values: array<string, mixed>, storedValues: array<string, mixed>, observedPresence: ?bool}
 */
final class MappedRowSet
{
    /** @var array<string, BufferedRowUpdate> */
    private array $updates = [];

    /** @var array<string, string>|null Unscoped key to the last write candidate on scoped tables. */
    private ?array $scopedWriters;

    /** @var array<string, true> Keys with conditional dependencies to check at the next owner read. */
    private array $conditionalKeys = [];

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
        private readonly bool $sortPlans = true,
    ) {
        $this->scopedWriters = [] === $mapping->scopeColumns ? null : [];
    }

    /**
     * Resolve a single-column mapped key or a complete named key through the column codecs.
     * @param array<string, mixed> $scope Physical column names and values shared by this row handle.
     */
    public function withKey(mixed $key, array $scope = []): MappedRowHandle
    {
        $key = [] === $scope ? $this->normalizeKey($key) : $this->scopedKey($key, $this->mapping->scope($scope));

        return new MappedRowHandle($this, $key, $this->generation);
    }

    /** @internal Receives a canonical row fingerprint. */
    public function hasPendingDeletion(string $fingerprint): bool
    {
        $update = $this->updates[$fingerprint] ?? null;

        return $update?->isDeleted() ?? false;
    }

    /** @internal */
    public function updateForHandle(
        MappedKey $key,
        string $fingerprint,
        int $generation,
        bool $write,
    ): BufferedRowUpdate {
        $this->assertHandleGeneration($generation);
        if (null !== $this->scopedWriters && $write) {
            $this->claimWrite($key, $fingerprint);
        }

        return $this->updates[$fingerprint] ??= $this->newUpdate($key);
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

    /** @internal Publish a validated optional edit. */
    public function acceptOptionalUpdate(BufferedRowUpdate $update): void
    {
        $this->updates[$update->key->fingerprint()] = $update;
    }

    /** @internal */
    public function trackConditionalUpdate(BufferedRowUpdate $update): void
    {
        if ([] !== $this->mapping->ownerColumns && [] !== $update->expressions()) {
            $this->conditionalKeys[$update->key->fingerprint()] = true;
        }
    }

    private function newUpdate(MappedKey $key): BufferedRowUpdate
    {
        if ([] === $this->memberships) {
            return new BufferedRowUpdate($key, $this->mapping);
        }
        $reconciled = $this->membershipFor($key)?->reconciled;

        return new BufferedRowUpdate(
            $key,
            $this->mapping,
            locallyAbsent: null !== $reconciled && !isset($reconciled[$key->fingerprint()]),
        );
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
        return $this->readMany($keys, $columns, observe: false, scope: $scope);
    }

    /**
     * Observe known keys as a group, returning one result per requested key in input order.
     *
     * @param iterable<mixed> $keys
     * @param array<string, mixed> $scope
     * @param list<string>|null $columns
     * @return list<array<string, mixed>|null>
     */
    public function observeMany(iterable $keys, ?array $columns = null, array $scope = []): array
    {
        return $this->observeManyProjectedColumns($keys, $columns, null, $scope);
    }

    /**
     * @internal Allows object views to hydrate additional columns outside their optimistic mapping.
     * @param iterable<mixed> $keys
     * @param array<string, mixed> $scope
     * @param list<string>|null $columns
     * @param array<string, true>|null $observedColumns
     * @return list<array<string, mixed>|null>
     */
    public function observeManyProjectedColumns(
        iterable $keys,
        ?array $columns,
        ?array $observedColumns,
        array $scope = [],
    ): array {
        return $this->readMany($keys, $columns, observe: true, observedColumns: $observedColumns, scope: $scope);
    }

    /**
     * @param iterable<mixed> $keys
     * @param array<string, mixed> $scope
     * @param list<string>|null $columns
     * @param array<string, true>|null $observedColumns
     * @return list<array<string, mixed>|null>
     */
    private function readMany(
        iterable $keys,
        ?array $columns,
        bool $observe,
        ?array $observedColumns = null,
        array $scope = [],
    ): array {
        $order = [];
        $requested = [];
        $normalizedScope = null;
        foreach ($keys as $key) {
            $key = [] === $scope
                ? $this->normalizeKey($key)
                : $this->scopedKey($key, $normalizedScope ??= $this->mapping->scope($scope));
            $fingerprint = $key->fingerprint();
            $order[] = $fingerprint;
            $requested[$fingerprint] ??= $key;
        }
        if ([] === $requested) {
            return [];
        }

        $projection = [] === $columns
            ? $this->mapping->keyColumns
            : $this->selectedColumns($columns, includeKeys: true);
        $toRead = [];
        $visible = [];
        $dependencies = [];
        foreach ($requested as $fingerprint => $key) {
            $pending = $this->updates[$fingerprint] ?? null;
            $visible[$fingerprint] = $this->isVisible($key, $pending);
            if ($visible[$fingerprint] && true !== $pending?->covers($projection)) {
                $toRead[$fingerprint] = $key;
                $dependencies += $pending?->dependenciesFor($projection) ?? [];
            }
        }
        $stored = [] === $toRead
            ? []
            : $this->adapter->rowsByKeys(
                $this->mapping->table,
                $toRead,
                $this->withDependencies($projection, $dependencies),
            );
        $updates = [];
        $results = [];
        foreach ($requested as $fingerprint => $key) {
            $pending = $this->updates[$fingerprint] ?? null;
            $row = $visible[$fingerprint]
                ? $this->overlayRow(
                    $key,
                    $stored[$fingerprint] ?? false,
                    $pending,
                    $projection,
                    trackStorage: $observe,
                    observedColumns: $observedColumns,
                )
                : null;
            $results[$fingerprint] = $row['values'] ?? null;
            if ($observe) {
                $updates[$fingerprint] = $this->observedUpdate($key, $pending, $row);
            }
        }
        foreach ($updates as $fingerprint => $update) {
            $this->updates[$fingerprint] = $update;
        }

        return array_map(static fn(string $fingerprint): ?array => $results[$fingerprint], $order);
    }

    /** @param RowView|null $view */
    private function observedUpdate(MappedKey $key, ?BufferedRowUpdate $pending, ?array $view): BufferedRowUpdate
    {
        $candidate = null === $pending ? $this->newUpdate($key) : clone $pending;
        $candidate->applyObservation($view['storedValues'] ?? null, $view['observedPresence'] ?? null);

        return $candidate;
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

    /** @param iterable<MappedRow> $rows */
    private function reconcile(?MappedKey $owner, iterable $rows): void
    {
        $desiredKeys = [];
        $desiredColumns = [];
        foreach ($rows as $row) {
            $key = $this->normalizeKey($row->key);
            if (!$this->belongsTo($key, $owner)) {
                throw new \InvalidArgumentException('Mapped row key does not belong to the declared owner.');
            }

            $values = [];
            foreach ($row->columns as $column => $value) {
                $values[$column] = $this->mapping->normalizeWritableValue($column, $value);
            }
            $fingerprint = $key->fingerprint();
            $desiredKeys[$fingerprint] = $key;
            $desiredColumns[$fingerprint] = [...($desiredColumns[$fingerprint] ?? []), ...$values];
        }

        foreach ($desiredColumns as $fingerprint => $values) {
            ($this->updates[$fingerprint] ?? null)?->assertCanUpsert($values);
            if (null !== $this->scopedWriters) {
                $this->claimWrite($desiredKeys[$fingerprint], $fingerprint);
            }
        }
        foreach ($desiredKeys as $fingerprint => $key) {
            $update = $this->updates[$fingerprint] ?? $this->newUpdate($key);
            $update->upsert($desiredColumns[$fingerprint]);
            $update->setColumns($desiredColumns[$fingerprint]);
            $this->updates[$fingerprint] = $update;
        }

        foreach ($this->updates as $fingerprint => $update) {
            if (isset($desiredKeys[$fingerprint]) || !$this->belongsTo($update->key, $owner)) {
                continue;
            }

            // Discard superseded writes, retaining expectations on the committed row.
            $update->excludeFromReconciliation();
        }
        $this->membership($owner)->reconciled = $desiredKeys;
    }

    /** An immutable snapshot of the buffered row changes and expectations. */
    public function updatePlan(): RowSetUpdatePlan
    {
        $memberships = $this->memberships;
        if ($this->sortPlans) {
            ksort($memberships, SORT_STRING);
        }
        $membershipPlans = [];
        $updatesByMembership = [];
        if ([] !== $memberships) {
            foreach ($this->updates as $update) {
                $updatesByMembership[$this->membershipIdForRow($update->key)][] = $update;
            }
        }
        foreach ($memberships as $id => $membership) {
            $retained = $membership->retained($updatesByMembership[$id] ?? []);
            $membershipPlans[] = new RowMembershipPlan(
                $membership->owner,
                $membership->expected,
                $membership->ignored,
                null === $retained ? null : array_values($retained),
            );
        }

        return new RowSetUpdatePlan($this->rowPlans(), $membershipPlans);
    }

    /**
     * @internal
     * @param list<string>|null $columns
     * @param array<string, true>|null $observedColumns
     * @return array<string, mixed>|null
     */
    public function readForHandle(
        MappedKey $key,
        int $generation,
        ?array $columns,
        bool $observe = false,
        ?array $observedColumns = null,
    ): ?array {
        $this->assertHandleGeneration($generation);
        $projection = [] === $columns
            ? $this->mapping->keyColumns
            : $this->selectedColumns($columns, includeKeys: true);
        $fingerprint = $key->fingerprint();
        $update = $this->updates[$fingerprint] ?? null;
        $row = null;
        if ($this->isVisible($key, $update)) {
            $stored = true === $update?->covers($projection)
                ? false
                : $this->adapter->row(
                    $this->mapping->table,
                    $key,
                    $this->withDependencies($projection, $update?->dependenciesFor($projection) ?? []),
                );
            $row = $this->overlayRow(
                $key,
                $stored,
                $update,
                $projection,
                trackStorage: $observe,
                observedColumns: $observedColumns,
            );
        }
        if ($observe) {
            $this->updates[$fingerprint] = $this->observedUpdate($key, $update, $row);
        }

        return $row['values'] ?? null;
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
     * @internal Observe membership and the storage inputs of the selected optimistic columns in one read.
     * @param list<string> $columns
     * @param array<string, true> $observedColumns
     * @return list<MappedRow>
     */
    public function observeProjectedRowsForOwner(MappedKey $owner, array $columns, array $observedColumns): array
    {
        return $this->readOwnerRows($this->normalizeOwner($owner), $columns, $observedColumns);
    }

    /**
     * Reads the complete item keys visible for this owner and observes their membership.
     *
     * @param MappedKey|array<string, mixed> $owner
     * @return list<MappedKey>
     */
    public function observeKeysForOwner(MappedKey|array $owner): array
    {
        $owner = $this->normalizeOwner($owner);
        $keys = array_column($this->readOwnerRows($owner, []), 'key');
        $this->expectKeys($owner, $keys);

        return $keys;
    }

    /**
     * @param list<string>|null $columns
     * @param array<string, true>|null $observedColumns Null reads without expectations, an empty set observes keys only.
     * @return list<MappedRow>
     */
    private function readOwnerRows(MappedKey $owner, ?array $columns, ?array $observedColumns = null): array
    {
        $projection = $this->selectedColumns($columns);
        $observeValues = null !== $observedColumns && [] !== $observedColumns;
        $updates = [];
        $rows = [];
        foreach ($this->storedOwnerRows($owner, $projection) as $row) {
            $storedKey = $this->mapping->key($row->key);
            $fingerprint = $storedKey->fingerprint();
            $update = $this->updates[$fingerprint] ?? null;
            if (!$this->isVisible($storedKey, $update)) {
                continue;
            }

            $key = true === $update?->writes() ? $update->key : $storedKey;
            $view = $this->overlayRow($key, $row->columns, $update, $projection, $observeValues, $observedColumns);
            assert(null !== $view, 'A visible stored row remains present.');
            $rows[$fingerprint] = new MappedRow($key, $view['values']);
            if ($observeValues) {
                $updates[$fingerprint] = $this->observedUpdate($key, $update, $view);
            }
        }

        foreach ($this->updates as $fingerprint => $update) {
            if (
                isset($rows[$fingerprint])
                || !$this->belongsTo($update->key, $owner)
                || !$this->isVisible($update->key, $update)
            ) {
                continue;
            }

            $view = $this->overlayRow($update->key, false, $update, $projection, $observeValues, $observedColumns);
            if (null !== $view) {
                $rows[$fingerprint] = new MappedRow($update->key, $view['values']);
                if ($observeValues) {
                    $updates[$fingerprint] = $this->observedUpdate($update->key, $update, $view);
                }
            }
        }
        ksort($rows, SORT_STRING);
        if (null !== $observedColumns) {
            $this->expectKeys($owner, array_column($rows, 'key'));
            foreach ($updates as $fingerprint => $update) {
                $this->updates[$fingerprint] = $update;
            }
        }

        return array_values($rows);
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
        if ([] !== $projection && [] !== $this->conditionalKeys) {
            $selected = $this->withDependencies($projection, $this->conditionalDependenciesForOwner(
                $owner,
                $projection,
            ));
        }

        return $this->adapter->rows($this->mapping->table, $selected, $owner);
    }

    /** @param list<string> $projection */
    private function canReadOwnerFromBuffer(MappedKey $owner, array $projection): bool
    {
        if (!isset($this->memberships[$owner->fingerprint()]->reconciled)) {
            return false;
        }

        // Reconciliation buffers every retained key. Later writes can change both membership and values.
        foreach ($this->updates as $update) {
            if (!$this->belongsTo($update->key, $owner) || !$this->isVisible($update->key, $update)) {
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
     * @return array<string, true>
     */
    private function conditionalDependenciesForOwner(MappedKey $owner, array $projection): array
    {
        $dependencies = [];
        foreach ($this->conditionalKeys as $fingerprint => $_) {
            $update = $this->updates[$fingerprint];
            if ([] === $update->expressions()) {
                unset($this->conditionalKeys[$fingerprint]);
                continue;
            }
            $sources = $update->dependenciesFor($projection);
            if ([] !== $sources && $this->belongsTo($update->key, $owner)) {
                $dependencies += $sources;
            }
        }

        return $dependencies;
    }

    /**
     * @param list<string> $projection
     * @param array<string, true> $dependencies
     * @return list<string>
     */
    private function withDependencies(array $projection, array $dependencies): array
    {
        return (
            [] === $dependencies ? $projection : [...$projection, ...array_diff(array_keys($dependencies), $projection)]
        );
    }

    /**
     * @param array<string, mixed>|false $stored False indicates no stored row.
     * @param list<string> $projection
     * @param array<string, true>|null $observedColumns
     * @return RowView|null
     */
    private function overlayRow(
        MappedKey $key,
        array|false $stored,
        ?BufferedRowUpdate $update,
        array $projection,
        bool $trackStorage = false,
        ?array $observedColumns = null,
    ): ?array {
        $writes = true === $update?->writes();
        if (false === $stored && (!$writes || true === $update?->updatesIfPresent())) {
            return null;
        }

        $insertIfAbsent = true === $update?->insertsIfAbsent();
        if (!$writes || $insertIfAbsent && false !== $stored) {
            $update = null;
        }
        $replacesStored = true === $update?->replacesStoredRow();
        $creating = true === $update?->canCreate() && (false === $stored || $replacesStored);
        $stored = false === $stored || $replacesStored ? [] : $stored;
        $written = $update?->writtenColumns() ?? [];
        $increments = $update?->increments() ?? [];
        $expressions = $update?->expressions() ?? [];
        $expressionInput = [] === $expressions ? [] : $key->values + $stored;
        $values = [];
        $storedValues = [];
        $observedPresence = null;
        foreach ($projection as $column) {
            $observe = $trackStorage && (null === $observedColumns || isset($observedColumns[$column]));
            if (isset($key->values[$column])) {
                $values[$column] = $key->values[$column];
                continue;
            }
            if (array_key_exists($column, $written)) {
                $values[$column] = $written[$column];
                if ($observe && $insertIfAbsent) {
                    $observedPresence = false;
                }
            } elseif (isset($expressions[$column])) {
                $used = [];
                $result = $expressions[$column]->value($expressionInput, $used, creating: $creating);
                if ([] === $result) {
                    continue;
                }
                $values[$column] = $result[0];
                if ($observe) {
                    $storedValues += array_diff_key($used, $key->values);
                    // Both branches can supply literals. The selected value then depends on presence alone.
                    if (
                        $update?->canCreate()
                        && [] === $storedValues
                        && [] === $expressions[$column]->value($key->values)
                    ) {
                        $observedPresence = !$creating;
                    }
                }
            } elseif (array_key_exists($column, $stored)) {
                $values[$column] = isset($increments[$column])
                    ? $this->mapping->column($column)->increment($stored[$column], $increments[$column])
                    : $stored[$column];
                if ($observe) {
                    $storedValues[$column] = $stored[$column];
                }
            } elseif ($creating && isset($increments[$column])) {
                $values[$column] = $this->mapping->column($column)->increment(0, $increments[$column]);
                if ($observe && !$replacesStored) {
                    $observedPresence = false;
                }
            }
        }

        return ['values' => $values, 'storedValues' => $storedValues, 'observedPresence' => $observedPresence];
    }

    /** @param list<mixed> $keys */
    public function expectSameRowKeys(array $keys): void
    {
        $this->assertWholeTableMembership();
        $this->expectKeys(null, array_map($this->normalizeKey(...), $keys));
    }

    /**
     * @param MappedKey|array<string, mixed> $owner
     * @param list<MappedKey|array<string, mixed>> $keys
     */
    public function expectSameRowKeysForOwner(MappedKey|array $owner, array $keys): void
    {
        $owner = $this->normalizeOwner($owner);
        $expected = [];
        foreach ($keys as $key) {
            $key = $this->normalizeKey($key);
            if (!$key->matches($owner)) {
                throw new \InvalidArgumentException('Expected mapped row key does not belong to the declared owner.');
            }
            $expected[] = $key;
        }
        $this->expectKeys($owner, $expected);
    }

    /** @param list<MappedKey> $keys */
    private function expectKeys(?MappedKey $owner, array $keys): void
    {
        $id = $owner?->fingerprint() ?? '';
        $membership = $this->memberships[$id] ?? new BufferedMembership($owner);
        $updates = null === $owner
            ? array_values($this->updates)
            : array_values(array_filter(
                $this->updates,
                static fn(BufferedRowUpdate $update): bool => $update->key->matches($owner),
            ));
        $membership->expect($keys, $updates);
        $this->memberships[$id] = $membership;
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

    public function hasPendingChanges(): bool
    {
        if ([] !== $this->memberships) {
            return true;
        }

        foreach ($this->updates as $update) {
            if ($update->hasPendingChanges()) {
                return true;
            }
        }

        return false;
    }

    public function clear(): void
    {
        ++$this->generation;
        $this->updates = [];
        if (null !== $this->scopedWriters) {
            $this->scopedWriters = [];
        }
        $this->conditionalKeys = [];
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

    private function isVisible(MappedKey $key, ?BufferedRowUpdate $update): bool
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

    /** @return list<RowUpdatePlan> */
    private function rowPlans(): array
    {
        $plans = [];
        foreach ($this->updates as $fingerprint => $update) {
            $plan = $update->toPlan();
            if (null !== $plan) {
                $plans[$fingerprint] = $plan;
            }
        }

        if ($this->sortPlans) {
            ksort($plans, SORT_STRING);
        }

        return array_values($plans);
    }
}
