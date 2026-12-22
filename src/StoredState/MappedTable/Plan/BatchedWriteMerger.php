<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;

/** @internal Decide whether two complete instructions can share one physical write. */
final class BatchedWriteMerger
{
    /** Independent increments may be interleaved within a run of the same kind. */
    public static function independent(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        if (
            [] === $step->increments
            || [] !== $step->setColumns
            || [] !== $step->initialValues
            || [] !== $step->expressions
        ) {
            return false;
        }
        foreach ($step->increments as $name => $delta) {
            $type = $mapping->column($name);
            if (!self::simpleType($type) || RowUpdatePlan::MODE_UPSERT === $step->mode && !self::fits($type, $delta)) {
                return false;
            }
        }

        return (
            RowUpdatePlan::MODE_UPDATE === $step->mode
            || RowUpdatePlan::MODE_UPSERT === $step->mode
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
        $upsert = RowUpdatePlan::MODE_UPSERT === $previous->mode;
        if (
            !$upsert && RowUpdatePlan::MODE_UPDATE !== $previous->mode
            || $previous->mode !== $next->mode
            || count($previous->setColumns) !== count($next->setColumns)
            || (count($previous->increments) + count($previous->expressions))
                !== (count($next->increments) + count($next->expressions))
            || $upsert
            && (
                [] !== $next->initialValues
                || [] !== $next->expressions
                || [] !== array_diff_key($previous->initialValues, $next->increments)
                || !self::completeCandidate($next, $mapping)
            )
        ) {
            return null;
        }

        // Replacing an assignment is safe only when the earlier value has already
        // passed the same validation PostgreSQL would perform on the column.
        foreach ($previous->setColumns as $name => $_) {
            if (!array_key_exists($name, $next->setColumns) || !self::simpleType($mapping->column($name))) {
                return null;
            }
        }

        $increments = [];
        $expressions = [];
        $initial = [];
        foreach ($next->increments as $name => $delta) {
            $type = $mapping->column($name);
            $range = isset($previous->increments[$name])
                ? IncrementRange::of($previous->increments[$name])
                : ($previous->expressions[$name] ?? null)?->relativeIncrements();
            if (null === $range || !self::simpleType($type)) {
                return null;
            }
            if (
                $upsert
                && (
                    !self::fits($type, $range->total)
                    || !self::fits($type, $delta)
                    || array_key_exists($name, $previous->initialValues)
                    && $previous->initialValues[$name] !== $range->total
                )
            ) {
                return null;
            }

            $range = $range->then($delta);
            if (null === $range || $upsert && !self::fits($type, $range->total)) {
                return null;
            }
            if (null !== $range->singleDelta()) {
                $increments[$name] = $range->total;
                continue;
            }

            // Preserve intermediate range checks on conflict, and the final total on creation.
            $expressions[$name] = ColumnExpression::stored($name, $type)->withIncrements($range);
            if ($upsert) {
                $initial[$name] = $range->total;
            }
        }

        foreach ($next->expressions as $name => $expression) {
            if (!isset($previous->expressions[$name]) || !self::simpleType($mapping->column($name))) {
                return null;
            }
            $combined = $expression->mergeAfter($previous->expressions[$name]);
            if (null === $combined) {
                return null;
            }
            $expressions[$name] = $combined;
        }

        return [] === $increments && [] === $expressions
            ? $next
            : $next->withOperations($increments, $expressions, $initial);
    }

    /** The insert candidate is validated before conflict handling. Keep unknown defaults and missing required values visible. */
    private static function completeCandidate(RowUpdatePlan $step, MappedRowSetMetadata $mapping): bool
    {
        foreach ($mapping->nonKeyColumns as $name) {
            $type = $mapping->column($name);
            if (
                (!$type->nullable || $type->hasDefault)
                && !isset($step->increments[$name])
                && !array_key_exists($name, $step->setColumns)
            ) {
                return false;
            }
        }
        return true;
    }

    private static function simpleType(MappedColumn $column): bool
    {
        return match ($column->sqlType) {
            'integer' => $column->codec instanceof IntegerCodec && $column->codec->int32,
            'bigint' => $column->codec instanceof IntegerCodec && !$column->codec->int32,
            // Even a non-unique B-tree index can reject an oversized intermediate value.
            'text' => !$column->indexed && $column->codec instanceof TextCodec,
            'boolean' => $column->codec instanceof BooleanCodec,
            default => false,
        };
    }

    private static function fits(MappedColumn $column, int $delta): bool
    {
        return 'bigint' === $column->sqlType || $delta >= -2_147_483_648 && $delta <= 2_147_483_647;
    }
}
