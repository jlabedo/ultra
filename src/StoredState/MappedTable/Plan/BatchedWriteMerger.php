<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSetMetadata;

/** @internal Decide whether two complete instructions can share one physical write. */
final class BatchedWriteMerger
{
    /** Simple assignments and increments can be interleaved within a run of the same kind. */
    public static function independent(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        if ([] !== $step->initialValues || [] !== $step->expressions) {
            return false;
        }
        $upsert = RowUpdatePlan::MODE_UPSERT === $step->mode;
        if (
            $upsert
                ? [] !== $mapping->scopeColumns || !self::completeCandidate($step, $mapping)
                : RowUpdatePlan::MODE_UPDATE !== $step->mode
        ) {
            return false;
        }
        foreach ($step->setColumns as $name => $_) {
            if (!$mapping->columns[$name]->canMerge) {
                return false;
            }
        }
        foreach ($step->increments as $name => $delta) {
            $type = $mapping->columns[$name];
            if (!$type->canMerge || $upsert && !self::fits($type, $delta)) {
                return false;
            }
        }
        return true;
    }

    /** The caller supplies plans for the same key with no intervening dependency. */
    public static function merge(
        RowUpdatePlan $previous,
        RowUpdatePlan $next,
        MappedRowSetMetadata $mapping,
    ): ?RowUpdatePlan {
        $upsert = RowUpdatePlan::MODE_UPSERT === $next->mode;
        if ($upsert) {
            if (
                RowUpdatePlan::MODE_UPSERT !== $previous->mode
                || !self::completeCandidate($next, $mapping)
                || [] !== array_diff_key($next->initialValues, $next->expressions)
            ) {
                return null;
            }
        } elseif (
            RowUpdatePlan::MODE_UPDATE !== $next->mode
            || !in_array(
                $previous->mode,
                [RowUpdatePlan::MODE_INSERT, RowUpdatePlan::MODE_UPSERT, RowUpdatePlan::MODE_UPDATE],
                true,
            )
        ) {
            return null;
        }

        // Each assignment in the second instruction sees the same preceding row.
        // Never feed another assignment from this instruction back into a calculation.
        $known = $previous->setColumns;
        foreach ($next->setColumns as $name => $_) {
            if (!array_key_exists($name, $known) || !$mapping->columns[$name]->canMerge) {
                return null;
            }
        }
        $sets = $next->setColumns + $known;
        $expressions = $previous->expressions;
        $increments = $previous->increments;
        $initial = $previous->initialValues;
        $deltas = $next->increments;
        foreach ($next->expressions as $name => $expression) {
            if (!$mapping->columns[$name]->canMerge) {
                return null;
            }
            if (array_key_exists($name, $known)) {
                $value = $expression->knownValue($known);
                if ([] === $value) {
                    return null;
                }
                $sets[$name] = $value[0];
                continue;
            }
            $delta = $expression->relativeIncrement();
            if (null !== $delta) {
                $deltas[$name] = $delta;
                continue;
            }
            if ($upsert || RowUpdatePlan::MODE_UPDATE !== $previous->mode || !isset($expressions[$name])) {
                return null;
            }
            $combined = $expression->mergeAfter($expressions[$name]);
            if (null === $combined) {
                return null;
            }
            $expressions[$name] = $combined;
        }

        foreach ($deltas as $name => $delta) {
            $type = $mapping->columns[$name];
            if (!$type->canMerge || $upsert && isset($next->increments[$name]) && !self::fits($type, $delta)) {
                return null;
            }
            if (isset($known[$name])) {
                $value = self::incrementValue($type, $known[$name], $delta);
                if (null === $value) {
                    return null;
                }
                $sets[$name] = $value;
                continue;
            }

            $prior = $increments[$name] ?? ($expressions[$name] ?? null)?->relativeIncrement();
            if ($previous->mode !== $next->mode || null === $prior) {
                return null;
            }
            $sum = Increment::combine($prior, $delta);
            if (null === $sum) {
                return null;
            }

            if ($upsert) {
                // A stored row can accept both deltas even when the combined insert candidate would overflow.
                $created = self::incrementValue($type, $initial[$name] ?? $prior, $delta);
                if (null === $created) {
                    return null;
                }
                if ($created !== $sum) {
                    $initial[$name] = $created;
                    $expressions[$name] = ColumnExpression::stored($name, $type)->incrementedBy($sum);
                    continue;
                }
                unset($initial[$name], $expressions[$name]);
            }
            $increments[$name] = $sum;
        }

        return $previous->withOperations($sets, $increments, $expressions, $initial);
    }

    /** A discarded creation can still have side effects through a default such as nextval(). */
    public static function canDiscardBeforeDelete(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        if (RowUpdatePlan::MODE_UPDATE === $step->mode) {
            return true;
        }
        foreach ($mapping->insertChecks as $name) {
            if ($mapping->columns[$name]->hasDefault && !self::supplies($step, $name)) {
                return false;
            }
        }
        return true;
    }

    /** Keep unknown defaults and missing required values visible to PostgreSQL. */
    private static function completeCandidate(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        foreach ($mapping->insertChecks as $name) {
            if (!self::supplies($step, $name)) {
                return false;
            }
        }
        return true;
    }

    private static function supplies(RowUpdatePlan $step, string $name): bool
    {
        return (
            isset($step->increments[$name])
            || array_key_exists($name, $step->setColumns)
            || array_key_exists($name, $step->initialValues)
        );
    }

    private static function incrementValue(MappedColumn $column, mixed $base, int $delta): ?int
    {
        if (!is_int($base) || !self::fits($column, $base)) {
            return null;
        }
        try {
            return $column->increment($base, $delta);
        } catch (\InvalidArgumentException|\OverflowException) {
            return null;
        }
    }

    private static function fits(MappedColumn $column, int $value): bool
    {
        return 'bigint' === $column->sqlType || $value >= -2_147_483_648 && $value <= 2_147_483_647;
    }
}
