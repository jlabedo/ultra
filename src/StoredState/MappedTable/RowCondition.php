<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Codec\IntegerCodec;
use Ultra\MappedTable\Plan\ColumnExpression;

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

    public static function atLeast(string $column, int $value): self
    {
        return new self($column, $value, atLeast: true);
    }

    /** @internal Bind the predicate to the expression visible at the time of the call. */
    public function bind(MappedRowSetMetadata $mapping, ColumnExpression $operand): ColumnExpression
    {
        $type = $mapping->column($this->column);
        if ($this->atLeast && !$type->codec instanceof IntegerCodec) {
            throw new \InvalidArgumentException('An ordered row condition requires the built-in integer codec.');
        }

        return $operand->comparedTo($mapping->normalizeValue($this->column, $this->value), $this->atLeast);
    }
}
