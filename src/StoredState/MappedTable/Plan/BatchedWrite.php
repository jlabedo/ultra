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

/** @internal Bind expressions once per instruction. No dependency can cross an instruction boundary. */
final class BatchedWrite
{
    /** @var array<string, ColumnExpression> */
    private array $expressions = [];

    public function __construct(
        private readonly MappedRowSetMetadata $mapping,
    ) {}

    /**
     * @param array<string, mixed>|RowChanges $values
     * @param array<string, mixed> $onInsert
     */
    public function compile(MappedKey $key, string $mode, array|RowChanges $values, array $onInsert = []): RowUpdatePlan
    {
        $this->expressions = [];
        $insert = RowUpdatePlan::MODE_INSERT === $mode;
        $create = $insert || RowUpdatePlan::MODE_INSERT_IF_ABSENT === $mode || RowUpdatePlan::MODE_UPSERT === $mode;
        $update = RowUpdatePlan::MODE_UPDATE === $mode || RowUpdatePlan::MODE_UPSERT === $mode;
        $initial = [];
        foreach ($onInsert as $column => $value) {
            $initial[$column] = $this->mapping->normalizeWritableValue($column, $value);
        }

        $increments = [];
        $sets = [];
        if ($values instanceof RowChanges) {
            foreach ($values->edits() as [$column, $operand, $when]) {
                $this->expressions[$column] = $this->bind($column, $operand, $when, $this->current(...));
            }
        } else {
            // Map assignments all see the same input row, as in a PostgreSQL SET list.
            foreach ($values as $column => $value) {
                if ($value instanceof Increment && !array_key_exists($column, $initial)) {
                    $increments[$column] = $value->deltaFor($this->mapping, $column);
                    continue;
                }
                if (
                    $value instanceof Column
                    || $value instanceof ColumnOperation
                    || $value instanceof BuiltinOperation
                ) {
                    $this->expressions[$column] = $this->bind($column, $value, null, $this->original(...));
                } else {
                    $sets[$column] = $this->mapping->normalizeWritableValue($column, $value);
                }
            }
        }

        $updates = [];
        $candidate = [] === $initial ? $key->values : $key->values + $initial;
        foreach ($this->expressions as $column => $expression) {
            $literal = $expression->literalValue();
            if ([] !== $literal) {
                $sets[$column] = $literal[0];
                continue;
            }
            $delta = $expression->relativeIncrements()?->singleDelta();
            if (null !== $delta) {
                if (!isset($initial[$column])) {
                    $increments[$column] = $delta;
                } else {
                    // The initial value changes the candidate only. References still see the original inputs.
                    $initial[$column] = $this->mapping->columns[$column]->increment($initial[$column], $delta);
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
            $type = $this->mapping->column($column);
            if (!$type->nullable && !$type->hasDefault) {
                throw new \LogicException(sprintf(
                    'Insert into "%s" requires a value for non-null column "%s" without a default.',
                    $this->mapping->table,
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

    private function original(string $column): ColumnExpression
    {
        return ColumnExpression::stored($column, $this->mapping->column($column));
    }

    private function current(string $column): ColumnExpression
    {
        return $this->expressions[$column] ?? $this->original($column);
    }

    /** @param \Closure(string): ColumnExpression $read */
    private function bind(string $column, mixed $value, ?RowCondition $when, \Closure $read): ColumnExpression
    {
        $type = $this->mapping->column($column);
        if (isset($this->mapping->keyColumnSet[$column])) {
            throw new \InvalidArgumentException(sprintf('Mapped key column "%s" cannot be written.', $column));
        }
        $next =
            $value instanceof Column || $value instanceof ColumnOperation || $value instanceof BuiltinOperation
                ? ColumnExpression::bindOperation($column, $this->mapping, $value, $read)
                : ColumnExpression::literal($column, $type, $this->mapping->normalizeValue($column, $value));

        return null === $when
            ? $next
            : $read($column)->withConditionalValue($when->bind($this->mapping, $read($when->column), $read), $next);
    }
}
