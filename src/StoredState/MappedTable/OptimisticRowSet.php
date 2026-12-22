<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BufferedMembership;
use Ultra\MappedTable\Buffer\OptimisticRowUpdate;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;

final class OptimisticRowSet
{
    /** @use RowSetOperations<OptimisticRowUpdate> */
    use RowSetOperations;

    /**
     * Resolve a single-column mapped key or a complete named key through the column codecs.
     * @param array<string, mixed> $scope Physical column names and values shared by this row handle.
     */
    public function withKey(mixed $key, array $scope = []): OptimisticRowHandle
    {
        $key = [] === $scope ? $this->normalizeKey($key) : $this->scopedKey($key, $this->mapping->scope($scope));

        return new OptimisticRowHandle($this, $key, $this->generation);
    }

    /** @internal */
    public function updateForHandle(
        MappedKey $key,
        string $fingerprint,
        int $generation,
        bool $write,
    ): OptimisticRowUpdate {
        $this->assertHandleGeneration($generation);
        if (null !== $this->scopedWriters && $write) {
            $this->claimWrite($key, $fingerprint);
        }

        return $this->updates[$fingerprint] ??= $this->newUpdate($key);
    }

    private function newUpdate(MappedKey $key): OptimisticRowUpdate
    {
        if ([] === $this->memberships) {
            return new OptimisticRowUpdate($key, $this->mapping);
        }
        $reconciled = $this->membershipFor($key)?->reconciled;

        return new OptimisticRowUpdate(
            $key,
            $this->mapping,
            locallyAbsent: null !== $reconciled && !isset($reconciled[$key->fingerprint()]),
        );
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
        $updates = [];
        $rows = $this->readMany(
            $keys,
            $columns,
            function (MappedKey $key, ?array $row) use (&$updates, $observedColumns): void {
                /** @var array<string, mixed>|null $row */
                $updates[$key->fingerprint()] = $this->observedUpdate($key, $row, $observedColumns);
            },
            $scope,
        );
        foreach ($updates as $fingerprint => $update) {
            $this->updates[$fingerprint] = $update;
        }
        return $rows;
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, true>|null $columns
     */
    private function observedUpdate(MappedKey $key, ?array $row, ?array $columns): OptimisticRowUpdate
    {
        $pending = $this->updates[$key->fingerprint()] ?? null;
        $candidate = null === $pending ? $this->newUpdate($key) : clone $pending;
        if (null !== $row) {
            $row = null === $columns ? $row : array_intersect_key($row, $columns);
            $row = array_diff_key($row, $key->values);
        }
        $candidate->applyObservation($row);
        return $candidate;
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
        $row = $this->readKey($key, $generation, $columns);
        if ($observe) {
            $this->updates[$key->fingerprint()] = $this->observedUpdate($key, $row, $observedColumns);
        }
        return $row;
    }

    /**
     * @internal Observe membership and the storage inputs of the selected optimistic columns in one read.
     * @param list<string> $columns
     * @param array<string, true> $observedColumns
     * @return list<MappedRow>
     */
    public function observeProjectedRowsForOwner(MappedKey $owner, array $columns, array $observedColumns): array
    {
        $owner = $this->normalizeOwner($owner);
        $rows = $this->readOwnerRows($owner, $columns);
        $updates = [];
        if ([] !== $observedColumns) {
            foreach ($rows as $row) {
                $key = $row->key;
                $updates[$key->fingerprint()] = $this->observedUpdate($key, $row->columns, $observedColumns);
            }
        }
        $this->expectKeys($owner, array_column($rows, 'key'));
        foreach ($updates as $fingerprint => $update) {
            $this->updates[$fingerprint] = $update;
        }
        return $rows;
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
                static fn(OptimisticRowUpdate $update): bool => $update->key->matches($owner),
            ));
        $membership->expect($keys, $updates);
        $this->memberships[$id] = $membership;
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

        if (null !== $this->scopedWriters) {
            foreach ($desiredKeys as $fingerprint => $key) {
                $this->claimWrite($key, $fingerprint);
            }
        }
        $this->applyReconciledRows($desiredKeys, $desiredColumns);

        foreach ($this->updates as $fingerprint => $update) {
            if (isset($desiredKeys[$fingerprint]) || !$this->belongsTo($update->key, $owner)) {
                continue;
            }

            // Discard superseded writes, retaining expectations on the committed row.
            $update->excludeFromReconciliation();
        }
        $this->membership($owner)->reconciled = $desiredKeys;
    }

    /**
     * @param array<string, MappedKey> $keys
     * @param array<string, array<string, mixed>> $columns
     */
    private function applyReconciledRows(array $keys, array $columns): void
    {
        foreach ($keys as $fingerprint => $key) {
            $this->updates[$fingerprint] ??= $this->newUpdate($key);
            $this->updates[$fingerprint]->reconcile($columns[$fingerprint]);
        }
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
