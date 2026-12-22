<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Column;
use Ultra\MappedTable\ColumnOperation;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;

/** @internal Compile writes for one row set. Only predicates on the original row can be shared. */
final class BatchedWrite
{
    /** @var \WeakMap<RowCondition, ColumnExpression>|null */
    private ?\WeakMap $conditions = null;

    public function __construct(
        private readonly MappedRowSetMetadata $mapping,
    ) {}

    /**
     * @param array<string, mixed>|RowChanges $values
     * @param array<string, mixed> $onInsert
     */
    public function compile(MappedKey $key, string $mode, array|RowChanges $values, array $onInsert = []): RowUpdatePlan
    {
        $mapping = $this->mapping;
        /** @var array<string, ColumnExpression> $expressions */
        $expressions = [];
        $insert = RowUpdatePlan::MODE_INSERT === $mode;
        $create = $insert || RowUpdatePlan::MODE_INSERT_IF_ABSENT === $mode || RowUpdatePlan::MODE_UPSERT === $mode;
        $update = RowUpdatePlan::MODE_UPDATE === $mode || RowUpdatePlan::MODE_UPSERT === $mode;
        $initial = [];
        foreach ($onInsert as $column => $value) {
            $initial[$column] = $mapping->normalizeWritableValue($column, $value);
        }

        $increments = [];
        $sets = [];
        if ($values instanceof RowChanges) {
            $read = static function (string $name) use (&$expressions, $mapping): ColumnExpression {
                return $expressions[$name] ?? $mapping->storedColumn($name);
            };
            foreach ($values->edits() as [$column, $operand, $when]) {
                $next = $this->bind($column, $operand, $read);
                $expressions[$column] = null === $when
                    ? $next
                    : $read($column)->withConditionalValue($this->condition($when, $expressions, $read), $next);
            }
        } else {
            // Map assignments all see the same input row, as in a PostgreSQL SET list.
            foreach ($values as $column => $value) {
                if ($value instanceof Increment && !array_key_exists($column, $initial)) {
                    $increments[$column] = $value->deltaFor($mapping, $column);
                    continue;
                }
                if (
                    $value instanceof Column
                    || $value instanceof ColumnOperation
                    || $value instanceof BuiltinOperation
                ) {
                    $expressions[$column] = $this->bind($column, $value, $mapping->storedColumn(...));
                } else {
                    $sets[$column] = $mapping->normalizeWritableValue($column, $value);
                }
            }
        }

        $updates = [];
        $candidate = [] === $initial ? $key->values : $key->values + $initial;
        foreach ($expressions as $column => $expression) {
            $literal = $expression->knownValue();
            if ([] !== $literal) {
                $sets[$column] = $literal[0];
                continue;
            }
            $delta = $expression->relativeIncrement();
            if (null !== $delta) {
                if (!isset($initial[$column])) {
                    $increments[$column] = $delta;
                } else {
                    // The initial value changes the candidate only. References still see the original inputs.
                    $initial[$column] = $mapping->columns[$column]->increment($initial[$column], $delta);
                    $updates[$column] = $expression;
                }
                continue;
            }
            if ($update) {
                $updates[$column] = $expression;
            }
            if (!$create) {
                continue;
            }
            $result = $expression->value($candidate, creating: true);
            if ([] !== $result) {
                if ($update) {
                    $initial[$column] = $result[0];
                } else {
                    $sets[$column] = $result[0];
                }
                continue;
            }
            $type = $mapping->column($column);
            if (!$type->nullable && !$type->hasDefault) {
                throw new \LogicException(sprintf(
                    'Insert into "%s" requires a value for non-null column "%s" without a default.',
                    $mapping->table,
                    $column,
                ));
            }
        }
        return new RowUpdatePlan(
            key: $key,
            expectedPresence: $insert ? RowUpdatePlan::EXPECTED_ABSENT : null,
            mode: $mode,
            expectedColumns: [],
            setColumns: $sets,
            increments: $increments,
            allowMissing: !$create,
            expressions: $updates,
            initialValues: [] === $initial || [] === $sets ? $initial : array_diff_key($initial, $sets),
        );
    }

    /** @param \Closure(string): ColumnExpression $read */
    private function bind(string $column, mixed $value, \Closure $read): ColumnExpression
    {
        $mapping = $this->mapping;
        $type = $mapping->column($column);
        if (isset($mapping->keyColumnSet[$column])) {
            throw new \InvalidArgumentException(sprintf('Mapped key column "%s" cannot be written.', $column));
        }
        return $value instanceof Column || $value instanceof ColumnOperation || $value instanceof BuiltinOperation
            ? ColumnExpression::bindOperation($column, $mapping, $value, $read)
            : ColumnExpression::literal($column, $type, $mapping->normalizeValue($column, $value));
    }

    /**
     * @param array<string, ColumnExpression> $edits
     * @param \Closure(string): ColumnExpression $read
     */
    private function condition(RowCondition $when, array $edits, \Closure $read): ColumnExpression
    {
        $cached = $this->conditions[$when] ?? null;
        if (null !== $cached && ([] === $edits || [] === array_intersect_key($cached->dependencies, $edits))) {
            return $cached;
        }

        $reusable = null === $cached;
        $expression = $when->bind($this->mapping, $read, $reusable);
        if ($reusable) {
            $this->conditions ??= new \WeakMap();
            $this->conditions[$when] = $expression;
        }
        return $expression;
    }
}
