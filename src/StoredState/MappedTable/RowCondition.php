<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\Schema\Codec\IntegerCodec;

/** A predicate on a mapped column at the point where a write is buffered. */
final readonly class RowCondition
{
    private function __construct(
        public string $column,
        private mixed $value,
        private bool $atLeast,
    ) {}

    public static function equals(string $column, mixed $value): self
    {
        return new self($column, $value, atLeast: false);
    }

    public static function atLeast(string $column, int|Column $value): self
    {
        return new self($column, $value, atLeast: true);
    }

    /**
     * @internal Bind the predicate to the expressions visible at the time of the call.
     * @param \Closure(string): ColumnExpression $read
     */
    public function bind(MappedRowSetMetadata $mapping, ColumnExpression $operand, \Closure $read): ColumnExpression
    {
        $type = $mapping->column($this->column);
        if ($this->atLeast && !$type->codec instanceof IntegerCodec) {
            throw new \InvalidArgumentException('An ordered row condition requires the built-in integer codec.');
        }

        $expected = $this->value instanceof Column
            ? ColumnExpression::reference($this->column, $mapping, $this->value, $read)
            : $mapping->normalizeValue($this->column, $this->value);

        return $operand->comparedTo($expected, $this->atLeast);
    }
}
