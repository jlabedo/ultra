<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedRowSetMetadata;

/** @internal Decide whether two complete instructions can share one physical write. */
final class BatchedWriteMerger
{
    /** Row-local updates and simple upserts can be interleaved within a run of the same kind. */
    public static function independent(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        // Updates can only observe their own key. A cross-key constraint already disables merging.
        if (RowUpdatePlan::MODE_UPDATE === $step->mode) {
            return true;
        }

        return (
            RowUpdatePlan::MODE_UPSERT === $step->mode
            && [] === $step->initialValues
            && [] === $step->expressions
            && [] === $mapping->scopeColumns
            && self::completeCandidate($step, $mapping)
        );
    }

    /** The caller supplies plans for the same key with no intervening dependency. */
    public static function merge(
        RowUpdatePlan $previous,
        RowUpdatePlan $next,
        MappedRowSetMetadata $mapping,
    ): ?RowUpdatePlan {
        if (RowUpdatePlan::MODE_UPSERT === $next->mode) {
            // An earlier creation ensures that only the conflict assignments can change the row.
            if (RowUpdatePlan::MODE_UPDATE === $previous->mode || !self::completeCandidate($next, $mapping)) {
                return null;
            }
        } elseif (RowUpdatePlan::MODE_UPDATE !== $next->mode) {
            return null;
        }

        if (RowUpdatePlan::MODE_INSERT_IF_ABSENT === $previous->mode) {
            if (!self::completeCandidate($previous, $mapping)) {
                return null;
            }
            $previous = $previous->withConflictUpdate();
        } elseif (RowUpdatePlan::MODE_DELETE === $previous->mode) {
            return null;
        }

        return new BatchedAssignments($previous, $mapping)->merge($next);
    }

    /** Keep unknown defaults and missing required values visible to PostgreSQL. */
    private static function completeCandidate(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        foreach ($mapping->insertChecks as $name) {
            if (!$step->supplies($name)) {
                return false;
            }
        }
        foreach ($step->increments as $name => $delta) {
            if (!$mapping->columns[$name]->fitsInteger($delta)) {
                return false;
            }
        }
        return true;
    }
}
