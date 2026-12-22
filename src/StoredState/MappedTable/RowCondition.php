<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\Comparison;
use Ultra\Schema\Codec\IntegerCodec;

/** A predicate on the row visible at the current edit in RowChanges. */
final readonly class RowCondition
{
    /**
     * @param Comparison|'all'|'any'|'not' $operator
     * @param list<self> $conditions
     */
    private function __construct(
        private Comparison|string $operator,
        public ?string $column = null,
        private mixed $value = null,
        private array $conditions = [],
    ) {}

    public static function equals(string $column, mixed $value): self
    {
        return new self(Comparison::Equal, $column, $value);
    }

    public static function notEquals(string $column, mixed $value): self
    {
        return new self(Comparison::NotEqual, $column, $value);
    }

    public static function lessThan(string $column, int|Column $value): self
    {
        return new self(Comparison::LessThan, $column, $value);
    }

    public static function atMost(string $column, int|Column $value): self
    {
        return new self(Comparison::AtMost, $column, $value);
    }

    public static function greaterThan(string $column, int|Column $value): self
    {
        return new self(Comparison::GreaterThan, $column, $value);
    }

    public static function atLeast(string $column, int|Column $value): self
    {
        return new self(Comparison::AtLeast, $column, $value);
    }

    public static function all(self $first, self ...$others): self
    {
        return [] === $others ? $first : new self('all', conditions: [$first, ...array_values($others)]);
    }

    public static function any(self $first, self ...$others): self
    {
        return [] === $others ? $first : new self('any', conditions: [$first, ...array_values($others)]);
    }

    public static function not(self $condition): self
    {
        return new self('not', conditions: [$condition]);
    }

    /**
     * @internal Bind all operands to the same snapshot of the row.
     * @param \Closure(string): ColumnExpression $read
     * @param \SplObjectStorage<self, ColumnExpression>|null $bound Shared predicates within this edit only.
     */
    public function bind(
        MappedRowSetMetadata $mapping,
        \Closure $read,
        ?\SplObjectStorage $bound = null,
    ): ColumnExpression {
        if (!$this->operator instanceof Comparison) {
            $bound ??= new \SplObjectStorage();
            /** @var \SplObjectStorage<self, ColumnExpression> $bound */
            $operands = [];
            foreach ($this->conditions as $condition) {
                $bound[$condition] ??= $condition->bind($mapping, $read, $bound);
                $operands[] = $bound[$condition];
            }
            assert([] !== $operands, 'A logical condition has at least one operand.');
            return ColumnExpression::logical($this->operator, $operands);
        }

        $column = $this->column;
        assert(null !== $column, 'A comparison always names a column.');
        $type = $mapping->column($column);
        if ($this->operator->ordered() && !$type->codec instanceof IntegerCodec) {
            throw new \InvalidArgumentException('An ordered row condition requires the built-in integer codec.');
        }
        $expected = $this->value instanceof Column
            ? ColumnExpression::reference($column, $mapping, $this->value, $read)
            : $mapping->normalizeValue($column, $this->value);

        return $read($column)->comparedTo($expected, $this->operator);
    }
}
