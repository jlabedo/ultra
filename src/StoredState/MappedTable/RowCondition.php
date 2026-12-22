<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\Comparison;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;

/** A predicate on the row visible at the current edit in RowChanges. */
final readonly class RowCondition
{
    /**
     * @param Comparison|'all'|'any'|'not' $operator
     * @param list<self> $conditions
     */
    private function __construct(
        private Comparison|string $operator,
        private ?string $column = null,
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
     * @param bool $reusable Cleared when any operand depends on this particular submission.
     * @param \SplObjectStorage<self, ColumnExpression>|null $bound Shared predicates within this edit only.
     */
    public function bind(
        MappedRowSetMetadata $mapping,
        \Closure $read,
        bool &$reusable,
        ?\SplObjectStorage $bound = null,
    ): ColumnExpression {
        if (!$this->operator instanceof Comparison) {
            $bound ??= new \SplObjectStorage();
            /** @var \SplObjectStorage<self, ColumnExpression> $bound */
            $operands = [];
            foreach ($this->conditions as $condition) {
                $bound[$condition] ??= $condition->bind($mapping, $read, $reusable, $bound);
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
        $operand = $read($column);
        $reusable = $reusable && $operand === $mapping->storedColumn($column);
        if ($this->value instanceof Column) {
            $expected = ColumnExpression::reference($column, $mapping, $this->value, $read);
            $reusable = $reusable && $expected === $mapping->storedColumn($this->value->name);
        } else {
            $expected = $mapping->normalizeValue($column, $this->value);
            // Mutable literals and application codecs must be captured again on every submission.
            $reusable =
                $reusable
                && (
                    null === $this->value
                    || $type->codec instanceof IntegerCodec
                    || $type->codec instanceof BooleanCodec
                    || $type->codec instanceof TextCodec
                );
        }

        return $operand->comparedTo($expected, $this->operator);
    }
}
