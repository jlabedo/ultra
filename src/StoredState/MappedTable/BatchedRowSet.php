<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BatchedRowUpdate;
use Ultra\MappedTable\Plan\BatchedWrite;
use Ultra\MappedTable\Plan\BatchedWriteMerger;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;

final class BatchedRowSet
{
    /** @use RowSetOperations<BatchedRowUpdate> */
    use RowSetOperations {
        clear as private clearRows;
    }

    /** @var list<RowUpdatePlan|RowMembershipPlan> */
    private array $journal = [];

    /** @var array<string, int> Journal positions in the current run of independent increments. */
    private array $incrementSlots = [];

    public function clear(): void
    {
        $this->clearRows();
        $this->journal = [];
        $this->incrementSlots = [];
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->journal;
    }

    /** @param array<string, mixed> $scope */
    public function withKey(mixed $key, array $scope = []): BatchedRowHandle
    {
        $key = [] === $scope ? $this->normalizeKey($key) : $this->scopedKey($key, $this->mapping->scope($scope));

        return new BatchedRowHandle($this, $key, $this->generation);
    }

    /**
     * @internal
     * @param array<string, mixed>|RowChanges $values
     * @param array<string, mixed> $onInsert
     */
    public function submit(
        MappedKey $key,
        int $generation,
        string $mode,
        array|RowChanges $values,
        array $onInsert = [],
    ): void {
        $this->assertHandleGeneration($generation);
        if (
            RowUpdatePlan::MODE_UPDATE === $mode
            && ([] === $values || $values instanceof RowChanges && $values->isEmpty())
        ) {
            return;
        }
        $step = new BatchedWrite($this->mapping)->compile($key, $mode, $values, $onInsert);
        if (null !== $this->scopedWriters) {
            $this->claimWrite($key, $key->fingerprint());
        }
        $this->append($step);
    }

    private function append(RowUpdatePlan $step): void
    {
        $id = $step->key->fingerprint();
        if ($this->mapping->mergeWrites) {
            $last = count($this->journal) - 1;
            $prior = $this->journal[$last] ?? null;
            $independent = BatchedWriteMerger::independent($step, $this->mapping);
            if (!$independent || !$prior instanceof RowUpdatePlan || $prior->mode !== $step->mode) {
                $this->incrementSlots = [];
            }

            $position = $this->incrementSlots[$id] ?? $last;
            $previous = $this->journal[$position] ?? null;
            if ($previous instanceof RowUpdatePlan && $previous->key->values === $step->key->values) {
                $merged = BatchedWriteMerger::merge($previous, $step, $this->mapping);
                if (null !== $merged) {
                    $this->journal[$position] = $merged;
                    $this->updates[$id]->replaceLast($merged);
                    return;
                }
            }
            if ($independent) {
                $this->incrementSlots[$id] = $last + 1;
            }
        }
        $this->updates[$id] ??= $this->newUpdate($step->key);
        $this->updates[$id]->append($step);
        $this->journal[] = $step;
    }

    private function newUpdate(MappedKey $key): BatchedRowUpdate
    {
        $keys = [] === $this->memberships ? null : $this->membershipFor($key)?->reconciled;
        return new BatchedRowUpdate($key, $this->mapping, null !== $keys && !isset($keys[$key->fingerprint()]));
    }

    /** @param iterable<MappedRow> $rows */
    private function reconcile(?MappedKey $owner, iterable $rows): void
    {
        $keys = [];
        $steps = [];
        foreach ($rows as $row) {
            $key = $this->normalizeKey($row->key);
            if (!$this->belongsTo($key, $owner)) {
                throw new \InvalidArgumentException('Mapped row key does not belong to the declared owner.');
            }
            $keys[$key->fingerprint()] = $key;
            $steps[] = new BatchedWrite($this->mapping)->compile($key, RowUpdatePlan::MODE_UPSERT, $row->columns);
        }
        if (null !== $this->scopedWriters) {
            foreach ($keys as $fingerprint => $key) {
                $this->claimWrite($key, $fingerprint);
            }
        }
        $this->incrementSlots = [];
        $this->journal[] = new RowMembershipPlan($owner, null, [], array_values($keys));
        foreach ($this->updates as $id => $update) {
            if (isset($keys[$id]) || !$this->belongsTo($update->key, $owner)) {
                continue;
            }

            $update->excludeFromReconciliation();
        }
        // A newly mentioned key may have been excluded by a previous reconciliation.
        foreach ($steps as $step) {
            $this->append($step);
        }
        $this->membership($owner)->reconciled = $keys;
    }

    public function updatePlan(): RowSetUpdatePlan
    {
        $rows = [];
        $memberships = [];
        $journal = $this->journal;
        foreach ($journal as $index => $entry) {
            if ($entry instanceof RowUpdatePlan) {
                $row = $entry->detached($this->mapping);
                if ($row !== $entry) {
                    $journal[$index] = $row;
                }
                $rows[] = $row;
            } else {
                $memberships[] = $entry;
            }
        }
        return new RowSetUpdatePlan($rows, $memberships, ordered: $journal);
    }

    /**
     * @internal
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    public function readForHandle(MappedKey $key, int $generation, ?array $columns): ?array
    {
        return $this->readKey($key, $generation, $columns);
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
        $sources = [];
        foreach ($this->updates as $update) {
            if ($update->isDeleted() || !$this->belongsTo($update->key, $owner)) {
                continue;
            }

            $sources += $update->dependenciesFor($projection);
        }
        $selected = [] === $projection ? $this->mapping->keyColumns : $projection;
        return $this->adapter->rows($this->mapping->table, $this->withDependencies($selected, $sources), $owner);
    }
}
