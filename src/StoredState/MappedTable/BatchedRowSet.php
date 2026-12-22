<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BatchedRowUpdate;
use Ultra\MappedTable\Plan\BatchedWrite;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;

final class BatchedRowSet
{
    /** @use RowSetOperations<BatchedRowUpdate> */
    use RowSetOperations {
        clear as private clearRows;
    }

    private ?BatchedWrite $compiler = null;

    /** @var array<int, RowUpdatePlan|RowMembershipPlan> Stable positions until the snapshot is built. */
    private array $journal = [];

    /** @var array<string, array<string, BatchedRowUpdate>>|null Built on the first owner read or reconciliation. */
    private ?array $byOwner = null;

    public function clear(): void
    {
        $this->clearRows();
        $this->compiler = null;
        $this->journal = [];
        $this->byOwner = null;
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
        $this->compiler ??= new BatchedWrite($this->mapping);
        $step = $this->compiler->compile($key, $mode, $values, $onInsert);
        if (null !== $this->scopedWriters) {
            $this->claimWrite($key, $key->fingerprint());
        }
        $this->append($step);
    }

    private function append(RowUpdatePlan $step, ?string $ownerId = null): void
    {
        $id = $step->key->fingerprint();
        $update = $this->updates[$id] ?? null;
        if (null === $update) {
            // Until the first owner operation, only a whole-table reconciliation can affect a new key.
            $ownerId ??= null === $this->byOwner ? '' : $this->membershipIdForRow($step->key);
            $keys = $this->memberships[$ownerId]->reconciled ?? null;
            $update = new BatchedRowUpdate($step->key, $this->mapping, null !== $keys && !isset($keys[$id]));
            $this->updates[$id] = $update;
            if ('' !== $ownerId) {
                $this->byOwner[$ownerId][$id] = $update;
            }
        }
        $update->append($step, $this->journal);
    }

    /** @return array<string, BatchedRowUpdate> */
    private function updatesForOwner(?MappedKey $owner): array
    {
        if (null === $owner) {
            return $this->updates;
        }
        if (null === $this->byOwner) {
            $this->byOwner = [];
            foreach ($this->updates as $id => $update) {
                $this->byOwner[$this->membershipIdForRow($update->key)][$id] = $update;
            }
        }
        return $this->byOwner[$owner->fingerprint()] ?? [];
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
            $this->compiler ??= new BatchedWrite($this->mapping);
            $steps[] = $this->compiler->compile($key, RowUpdatePlan::MODE_UPSERT, $row->columns);
        }
        if (null !== $this->scopedWriters) {
            foreach ($keys as $fingerprint => $key) {
                $this->claimWrite($key, $fingerprint);
            }
        }
        $this->journal[] = new RowMembershipPlan($owner, null, [], array_values($keys));
        foreach ($this->updatesForOwner($owner) as $id => $update) {
            $update->endSequence(retained: isset($keys[$id]));
        }
        // A newly mentioned key may have been excluded by a previous reconciliation.
        $ownerId = $owner?->fingerprint() ?? '';
        foreach ($steps as $step) {
            $this->append($step, $ownerId);
        }
        $this->membership($owner)->reconciled = $keys;
    }

    public function updatePlan(): RowSetUpdatePlan
    {
        $rows = [];
        $memberships = [];
        $journal = array_values($this->journal);
        $onlyRows = [] === $this->memberships;
        foreach ($journal as $index => $entry) {
            if ($entry instanceof RowUpdatePlan) {
                $row = $entry->detached($this->mapping);
                if ($row !== $entry) {
                    $journal[$index] = $row;
                }
                if (!$onlyRows) {
                    $rows[] = $row;
                }
            } else {
                $memberships[] = $entry;
            }
        }
        if ($onlyRows) {
            /** @var list<RowUpdatePlan> $journal */
            $rows = $journal;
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
        foreach ($this->updatesForOwner($owner) as $update) {
            if ($update->isDeleted()) {
                continue;
            }

            $sources += $update->dependenciesFor($projection);
        }
        $selected = [] === $projection ? $this->mapping->keyColumns : $projection;
        return $this->adapter->rows($this->mapping->table, $this->withDependencies($selected, $sources), $owner);
    }
}
