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

    private ?BatchedWrite $compiler = null;

    /** @var array<int, RowUpdatePlan|RowMembershipPlan> Stable positions until the snapshot is built. */
    private array $journal = [];

    /** @var array<int, int> Preceding positions for unmerged writes to the same key. */
    private array $predecessors = [];
    private int $cursor = 0;
    /** A cleanup or SQL default can observe writes to any key before this position. */
    private int $mergeStart = 0;

    /** Journal positions from here can be combined across independent keys in the same mode. */
    private int $runStart = 0;

    public function clear(): void
    {
        $this->clearRows();
        $this->compiler = null;
        $this->journal = [];
        $this->predecessors = [];
        $this->cursor = 0;
        $this->mergeStart = 0;
        $this->runStart = 0;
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

    private function append(RowUpdatePlan $step): void
    {
        $id = $step->key->fingerprint();
        $this->updates[$id] ??= $this->newUpdate($step->key);
        $update = $this->updates[$id];
        $cursor = $this->cursor;
        if ($this->mapping->evaluatesSqlDefault($step)) {
            $this->mergeStart = $cursor + 1;
            $this->predecessors = [];
        } elseif ($this->mapping->mergeWrites) {
            if ($update->skips($step->mode)) {
                return;
            }
            if (RowUpdatePlan::MODE_DELETE === $step->mode) {
                $this->appendDelete($update, $step);
                return;
            }
            $last = $this->journal[$cursor - 1] ?? null;
            if (!$last instanceof RowUpdatePlan || $last->mode !== $step->mode) {
                $this->runStart = $cursor;
            }
            if (!BatchedWriteMerger::independent($step, $this->mapping)) {
                $this->runStart = $cursor + 1;
            }

            // An adjacent pair can have a local merge rule even when it cannot cross another key.
            $position = $update->position;
            if (
                null !== $position
                && $position >= $this->mergeStart
                && ($position === ($cursor - 1) || $position >= $this->runStart)
            ) {
                $previous = $this->journal[$position];
                assert($previous instanceof RowUpdatePlan, 'A per-key position always points to a row write.');
                $merged = BatchedWriteMerger::merge($previous, $step, $this->mapping);
                if (null !== $merged) {
                    $this->journal[$position] = $merged;
                    $update->replaceLast($merged);
                    return;
                }
            }
            if (null !== $position) {
                $this->predecessors[$cursor] = $position;
            }
        }
        $update->append($step, $cursor);
        $this->journal[$this->cursor++] = $step;
    }

    /** Walk only this key's writes since the last cleanup or database default. */
    private function appendDelete(BatchedRowUpdate $update, RowUpdatePlan $delete): void
    {
        $position = $update->position;
        while (null !== $position && $position >= $this->mergeStart) {
            $step = $this->journal[$position];
            assert($step instanceof RowUpdatePlan, 'A predecessor always belongs to the same key.');
            if (RowUpdatePlan::MODE_DELETE === $step->mode) {
                $update->markAbsent($position);
                return;
            }
            $previous = $this->predecessors[$position] ?? null;
            unset($this->journal[$position], $this->predecessors[$position]);
            $position = $previous;
        }

        // A successful strict insertion proves absence. A retained creation still needs a DELETE.
        if (null === $position && $update->startsAbsent) {
            $update->markAbsent();
            return;
        }
        $update->markAbsent($this->cursor);
        $this->journal[$this->cursor++] = $delete;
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
            $this->compiler ??= new BatchedWrite($this->mapping);
            $steps[] = $this->compiler->compile($key, RowUpdatePlan::MODE_UPSERT, $row->columns);
        }
        if (null !== $this->scopedWriters) {
            foreach ($keys as $fingerprint => $key) {
                $this->claimWrite($key, $fingerprint);
            }
        }
        $this->journal[$this->cursor++] = new RowMembershipPlan($owner, null, [], array_values($keys));
        $this->mergeStart = $this->cursor;
        $this->predecessors = [];
        foreach ($this->updates as $id => $update) {
            if (isset($keys[$id]) || !$this->belongsTo($update->key, $owner)) {
                continue;
            }

            $update->markAbsent();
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
