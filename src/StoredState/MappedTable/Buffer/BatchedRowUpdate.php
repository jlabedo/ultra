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
    /** @var list<RowUpdatePlan> */
    private array $steps = [];
    /** null means presence still depends on storage. */
    private ?bool $present;
    private bool $startsAbsent;

    public function __construct(
        public readonly MappedKey $key,
        private readonly MappedRowSetMetadata $mapping,
        bool $locallyAbsent = false,
    ) {
        $this->present = $locallyAbsent ? false : null;
        $this->startsAbsent = $locallyAbsent;
    }

    public function append(RowUpdatePlan $step): void
    {
        switch ($step->mode) {
            case RowUpdatePlan::MODE_DELETE:
                $this->excludeFromReconciliation();
                return;
            case RowUpdatePlan::MODE_INSERT:
                // A preview assumes that the strict insertion will succeed.
                $this->steps = [];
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
        $this->steps[] = $step;
    }

    /** Merging preserves presence. An update of a known missing row has no read-side step. */
    public function replaceLast(RowUpdatePlan $step): void
    {
        if ([] !== $this->steps) {
            $this->steps[count($this->steps) - 1] = $step;
        }
    }

    public function excludeFromReconciliation(): void
    {
        $this->steps = [];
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
        $last = $this->steps[count($this->steps) - 1];
        if (
            RowUpdatePlan::MODE_INSERT_IF_ABSENT !== $last->mode
            && [] === array_diff_key(
                array_fill_keys($projection, true),
                $last->setColumns,
                $this->mapping->keyColumnSet,
            )
        ) {
            return true;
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
        $needed = array_fill_keys($projection, true);
        for ($i = count($this->steps) - 1; $i >= 0; --$i) {
            $step = $this->steps[$i];
            if (null !== $outputs) {
                $outputs[$i] = $needed;
            }
            if (RowUpdatePlan::MODE_INSERT_IF_ABSENT === $step->mode) {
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
        $row = $this->startsAbsent || false === $stored ? null : $this->key->values + $stored;
        $outputs = [];
        $this->dependenciesFor($projection, $outputs);
        $implicit = [];
        foreach ($this->steps as $i => $step) {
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

        $result = [];
        foreach ($projection as $name) {
            if (null === $row || !array_key_exists($name, $row)) {
                continue;
            }

            $result[$name] = $this->mapping->column($name)->copy($row[$name]);
        }
        return $result;
    }
}
