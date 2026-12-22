<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\RowUpdatePlan;

/**
 * @internal Per-key index for reads. Discarding obsolete history here never affects the flush journal.
 */
final class BatchedRowUpdate
{
    /** A cancellation or a reconciliation can establish absence without a row instruction. */
    public private(set) ?int $position = null;

    // Most keys have only one instruction. Allocate a history only for an unmerged predecessor.
    private ?RowUpdatePlan $last = null;
    /** @var list<RowUpdatePlan> */
    private array $previous = [];
    /** null means presence still depends on storage. */
    private ?bool $present;
    public private(set) bool $startsAbsent;

    public function __construct(
        public readonly MappedKey $key,
        private readonly MappedRowSetMetadata $mapping,
        bool $locallyAbsent = false,
    ) {
        $this->present = $locallyAbsent ? false : null;
        $this->startsAbsent = $locallyAbsent;
    }

    public function append(RowUpdatePlan $step, int $position): void
    {
        $this->position = $position;
        switch ($step->mode) {
            case RowUpdatePlan::MODE_DELETE:
                $this->markAbsent($position);
                return;
            case RowUpdatePlan::MODE_INSERT:
                // A preview assumes that the strict insertion will succeed.
                $this->last = null;
                $this->previous = [];
                $this->startsAbsent = true;
                $this->present = true;
                break;
            case RowUpdatePlan::MODE_INSERT_IF_ABSENT:
                if (true === $this->present) {
                    return;
                }
                $this->present = true;
                break;
            case RowUpdatePlan::MODE_UPSERT:
                $this->present = true;
                break;
            case RowUpdatePlan::MODE_UPDATE:
                if (false === $this->present) {
                    return;
                }
                break;
        }
        if (null !== $this->last) {
            $this->previous[] = $this->last;
        }
        $this->last = $step;
    }

    /** Merging preserves presence. An update of a known missing row has no read-side step. */
    public function replaceLast(RowUpdatePlan $step): void
    {
        if (null !== $this->last) {
            $this->last = $step;
        }
    }

    public function markAbsent(?int $position = null): void
    {
        $this->position = $position;
        $this->last = null;
        $this->previous = [];
        $this->startsAbsent = true;
        $this->present = false;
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
                $result[$name] = is_scalar($value) ? $value : $this->mapping->column($name)->copy($value);
            } elseif (isset($this->key->values[$name])) {
                $result[$name] = $this->key->values[$name];
            }
        }
        return $result;
    }
}
