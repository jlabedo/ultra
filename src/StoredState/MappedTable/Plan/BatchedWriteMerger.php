<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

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
        $upsert = RowUpdatePlan::MODE_UPSERT === $previous->mode;
        if (
            !$upsert && RowUpdatePlan::MODE_UPDATE !== $previous->mode
            || $previous->mode !== $next->mode
            || count($previous->setColumns) !== count($next->setColumns)
            || (count($previous->increments) + count($previous->expressions))
                !== (count($next->increments) + count($next->expressions))
            || $upsert
            && (
                !self::completeCandidate($next, $mapping)
                || [] !== array_diff_key($previous->initialValues, $previous->expressions)
                || [] !== array_diff_key($next->initialValues, $next->expressions)
            )
        ) {
            return null;
        }

        // Replacing an assignment is safe only when the earlier value has already
        // passed the same validation PostgreSQL would perform on the column.
        foreach ($previous->setColumns as $name => $_) {
            if (!array_key_exists($name, $next->setColumns) || !$mapping->columns[$name]->canMerge) {
                return null;
            }
        }

        $deltas = $next->increments;
        $expressions = [];
        foreach ($next->expressions as $name => $expression) {
            $delta = $expression->relativeIncrements()?->singleDelta();
            if (null !== $delta) {
                $deltas[$name] = $delta;
                continue;
            }
            if ($upsert || !isset($previous->expressions[$name]) || !$mapping->columns[$name]->canMerge) {
                return null;
            }
            $combined = $expression->mergeAfter($previous->expressions[$name]);
            if (null === $combined) {
                return null;
            }
            $expressions[$name] = $combined;
        }

        $increments = [];
        $initial = [];
        foreach ($deltas as $name => $delta) {
            $type = $mapping->columns[$name];
            $prior = $previous->increments[$name] ?? ($previous->expressions[$name] ?? null)?->relativeIncrements();
            if (null === $prior || !$type->canMerge) {
                return null;
            }
            $combined = IncrementRange::combine($prior, $delta);
            if (null === $combined) {
                return null;
            }

            // Only the first onInsert base is used, but both insert candidates must pass validation.
            if ($upsert) {
                $first = $previous->initialValues[$name] ?? $previous->increments[$name];
                $second = $next->initialValues[$name] ?? $delta;
                if (!is_int($first) || !is_int($second) || !self::fits($type, $first) || !self::fits($type, $second)) {
                    return null;
                }
                try {
                    $created = $type->increment($first, $delta);
                } catch (\InvalidArgumentException|\OverflowException) {
                    // A stored row with another starting value may still accept both increments.
                    return null;
                }
                if ($created !== $combined) {
                    $initial[$name] = $created;
                }
            }

            if (is_int($combined) && !isset($initial[$name])) {
                $increments[$name] = $combined;
            } else {
                $range = is_int($combined) ? IncrementRange::of($combined) : $combined;
                $expressions[$name] = ColumnExpression::stored($name, $type)->withIncrements($range);
            }
        }

        return [] === $deltas && [] === $expressions
            ? $next
            : $next->withOperations($increments, $expressions, $initial);
    }

    /** Keep unknown defaults and missing required values visible to PostgreSQL. */
    private static function completeCandidate(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        foreach ($mapping->insertChecks as $name) {
            if (
                !isset($step->increments[$name])
                && !array_key_exists($name, $step->setColumns)
                && !array_key_exists($name, $step->initialValues)
            ) {
                return false;
            }
        }
        return true;
    }

    private static function fits(MappedColumn $column, int $delta): bool
    {
        return 'bigint' === $column->sqlType || $delta >= -2_147_483_648 && $delta <= 2_147_483_647;
    }
}
