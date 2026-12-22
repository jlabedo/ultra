<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\BatchedWriteMerger;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;

/** @internal Compaction and read-your-writes state for one key. */
final class BatchedRowUpdate
{
    /** Only writes since the last deletion or relevant reconciliation can be replaced or cancelled. */
    private ?int $position = null;
    /** @var list<int> */
    private array $earlierPositions = [];
    /** A row may remain in storage after discarding all replaceable writes. */
    private bool $needsDelete;

    // Most keys have only one instruction. Allocate a history only for an unmerged predecessor.
    private ?RowUpdatePlan $last = null;
    /** @var list<RowUpdatePlan> */
    private array $previous = [];
    /** null means presence still depends on storage. */
    private ?bool $present;
    /** Reads may still use the full history of a creation retained by a reconciliation. */
    private bool $startsAbsent;

    public function __construct(
        public readonly MappedKey $key,
        private readonly MappedRowSetMetadata $mapping,
        bool $locallyAbsent = false,
    ) {
        $this->present = $locallyAbsent ? false : null;
        $this->startsAbsent = $locallyAbsent;
        $this->needsDelete = !$locallyAbsent;
    }

    /** Presence alone can determine whether an instruction changes the row. */
    private function skips(string $mode): bool
    {
        return match ($this->present) {
            true => RowUpdatePlan::MODE_INSERT_IF_ABSENT === $mode,
            false => RowUpdatePlan::MODE_UPDATE === $mode || RowUpdatePlan::MODE_DELETE === $mode,
            null => false,
        };
    }

    /** @param array<int, RowUpdatePlan|RowMembershipPlan> $journal */
    public function append(RowUpdatePlan $step, array &$journal): void
    {
        $merge = $this->mapping->mergeWrites;
        if (!$merge) {
            // Ordered writes reach storage even when they have no effect on the preview.
            $journal[] = $step;
        }
        if ($this->skips($step->mode)) {
            return;
        }
        if (RowUpdatePlan::MODE_DELETE === $step->mode) {
            if ($merge) {
                foreach ($this->earlierPositions as $position) {
                    unset($journal[$position]);
                }
                if (null !== $this->position) {
                    unset($journal[$this->position]);
                }
                if ($this->needsDelete) {
                    $journal[] = $step;
                }
            }
            $this->endSequence(retained: false);
            return;
        }

        if ($merge) {
            if (null !== $this->position) {
                assert(null !== $this->last, 'A replaceable write is also the latest read step.');
                $merged = BatchedWriteMerger::merge($this->last, $step, $this->mapping);
                if (null !== $merged) {
                    $journal[$this->position] = $merged;
                    $this->last = $merged;
                    return;
                }
                $this->earlierPositions[] = $this->position;
            }
            $journal[] = $step;
            $this->position = array_key_last($journal);
        }

        if (RowUpdatePlan::MODE_INSERT === $step->mode) {
            // A successful strict insertion proves absence.
            $this->previous = [];
            $this->startsAbsent = true;
            $this->needsDelete = false;
        } elseif (null !== $this->last) {
            $this->previous[] = $this->last;
        }
        if (RowUpdatePlan::MODE_UPDATE !== $step->mode) {
            $this->present = true;
        }
        $this->last = $step;
    }

    /** A deletion or membership cleanup freezes earlier journal positions. */
    public function endSequence(bool $retained): void
    {
        $this->position = null;
        $this->earlierPositions = [];
        if (!$retained) {
            $this->last = null;
            $this->previous = [];
            $this->startsAbsent = true;
            $this->present = false;
        }
        // A retained creation still contributes to reads and needs a physical DELETE.
        $this->needsDelete = false !== $this->present;
    }

    public function isDeleted(): bool
    {
        return false === $this->present;
    }

    public function updatesIfPresent(): bool
    {
        return null === $this->present;
    }

    public function hasWriteIntent(): bool
    {
        return true;
    }

    public function writes(): bool
    {
        return true;
    }

    /** @param list<string> $projection */
    public function covers(array $projection): bool
    {
        if ($this->startsAbsent) {
            return true;
        }
        if (null === $this->present) {
            return false;
        }
        if ($this->assignsProjection($projection)) {
            return true;
        }
        // A single simple write cannot derive any other column from a stored key alone.
        if ([] === $this->previous && [] === $this->last?->expressions) {
            return false;
        }

        // A stored row with only its key known is sufficient if no unknown value
        // survives and creation produces the same projection.
        try {
            $existing = $this->project([], $projection);
            if (count($existing) < count($projection)) {
                return false;
            }
            $created = $this->project(false, $projection);
        } catch (\Throwable) {
            // Either hypothetical row can fail, including inside application code.
            // Resolve presence first. Errors on the actual row propagate from project().
            return false;
        }
        foreach ($existing as $name => $value) {
            if (
                !array_key_exists($name, $created)
                || !$this->mapping->column($name)->equivalent($value, $created[$name])
            ) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $projection */
    private function assignsProjection(array $projection): bool
    {
        $last = $this->last;
        if (null === $last) {
            return false;
        }
        foreach ($projection as $name) {
            if (isset($this->key->values[$name])) {
                continue;
            }
            if (RowUpdatePlan::MODE_INSERT_IF_ABSENT === $last->mode || !array_key_exists($name, $last->setColumns)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string> $projection
     * @return array<string, true>|null
     */
    public function readDependencies(array $projection): ?array
    {
        return $this->covers($projection) ? null : $this->dependenciesFor($projection);
    }

    /**
     * Walk backwards so a later copy reads the right version of its source, even
     * when another instruction subsequently overwrites the source.
     * @param list<string> $projection
     * @param array<int, array<string, true>>|null $outputs Requested columns after each step.
     * @return array<string, true>
     */
    public function dependenciesFor(array $projection, ?array &$outputs = null): array
    {
        if (null === $this->last) {
            return [];
        }
        $needed = array_fill_keys($projection, true);
        for ($i = count($this->previous); $i >= 0; --$i) {
            $step = $this->previous[$i] ?? $this->last;
            if (null !== $outputs) {
                $outputs[$i] = $needed;
            }
            if (
                RowUpdatePlan::MODE_INSERT_IF_ABSENT === $step->mode
                || [] === $step->setColumns && [] === $step->expressions
            ) {
                continue;
            }
            $inputs = array_diff_key($needed, $step->setColumns, $step->expressions);
            foreach ($step->expressions as $name => $expression) {
                if (!isset($needed[$name])) {
                    continue;
                }

                $inputs += $expression->dependencies;
            }
            $needed = $inputs;
        }

        return array_diff_key($needed, $this->mapping->keyColumnSet);
    }

    /**
     * @param array<string, mixed>|false $stored
     * @param list<string> $projection
     * @return array<string, mixed>
     */
    public function project(array|false $stored, array $projection): array
    {
        $last = $this->last;
        if (null === $last) {
            return [];
        }
        if ($this->assignsProjection($projection)) {
            return $this->select($last->setColumns, $projection);
        }
        $row = $this->startsAbsent || false === $stored ? null : $this->key->values + $stored;
        $outputs = [];
        if ([] === $this->previous) {
            $outputs[] = array_fill_keys($projection, true);
        } else {
            $this->dependenciesFor($projection, $outputs);
        }
        $implicit = [];
        for ($i = 0, $end = count($this->previous); $i <= $end; ++$i) {
            $step = $this->previous[$i] ?? $last;
            if (null === $row) {
                if (RowUpdatePlan::MODE_UPDATE === $step->mode) {
                    continue;
                }
                $implicit = $this->mapping->creationDefaults();
                $row =
                    $this->key->values
                    + $step->initialValues
                    + $step->setColumns
                    + $step->increments
                    + array_filter($implicit, static fn(mixed $value): bool => null !== $value);
                continue;
            }
            if (RowUpdatePlan::MODE_INSERT_IF_ABSENT === $step->mode) {
                continue;
            }
            $next = $step->setColumns + $row;
            foreach ($step->increments as $name => $delta) {
                if (!isset($outputs[$i][$name]) || !array_key_exists($name, $row)) {
                    continue;
                }

                $next[$name] = $this->mapping->column($name)->increment($row[$name], $delta);
            }
            foreach ($step->expressions as $name => $expression) {
                if (!isset($outputs[$i][$name])) {
                    continue;
                }
                $value = $expression->value($row + $implicit);
                if ([] === $value) {
                    unset($next[$name]);
                } else {
                    $next[$name] = $value[0];
                }
            }
            $row = $next;
        }

        return null === $row ? [] : $this->select($row, $projection);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $projection
     * @return array<string, mixed>
     */
    private function select(array $row, array $projection): array
    {
        $result = [];
        foreach ($projection as $name) {
            if (array_key_exists($name, $row)) {
                $value = $row[$name];
                $result[$name] = is_scalar($value) ? $value : $this->mapping->copyValue($name, $value);
            } elseif (isset($this->key->values[$name])) {
                $result[$name] = $this->key->values[$name];
            }
        }
        return $result;
    }
}
