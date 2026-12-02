<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Codec\IntegerCodec;
use Ultra\MappedTable\MappedColumn;

/**
 * @internal An immutable expression over the stored row.
 *
 * @phpstan-type Operation array{kind: 'stored'}|array{kind: 'literal', value: mixed}
 *     |array{kind: 'increment', base: self, delta: int, sqlType: 'integer'|'bigint'}
 *     |array{kind: 'comparison', operand: self, value: mixed, atLeast: bool}
 *     |array{kind: 'conditional', condition: self, ifTrue: self, otherwise: self}
 */
final readonly class ColumnExpression
{
    /**
     * @param array<string, true> $dependencies
     * @param Operation $operation
     */
    private function __construct(
        private string $column,
        private MappedColumn $type,
        public array $dependencies,
        private array $operation,
    ) {}

    public static function stored(string $column, MappedColumn $type): self
    {
        return new self($column, $type, [$column => true], ['kind' => 'stored']);
    }

    public static function literal(string $column, MappedColumn $type, mixed $value): self
    {
        return new self($column, $type, [], ['kind' => 'literal', 'value' => $value]);
    }

    public function incrementedBy(int $delta): self
    {
        $codec = $this->type->codec;
        if (!$codec instanceof IntegerCodec) {
            throw new \LogicException('An increment expression requires the built-in integer codec.');
        }

        return new self($this->column, $this->type, $this->dependencies, [
            'kind' => 'increment',
            'base' => $this,
            'delta' => $delta,
            'sqlType' => $codec->int32 ? 'integer' : 'bigint',
        ]);
    }

    public function comparedTo(mixed $value, bool $atLeast = false): self
    {
        return new self($this->column, $this->type, $this->dependencies, [
            'kind' => 'comparison',
            'operand' => $this,
            'value' => $value,
            'atLeast' => $atLeast,
        ]);
    }

    public function withConditionalValue(self $condition, self $ifTrue): self
    {
        return new self(
            $this->column,
            $this->type,
            $condition->dependencies + $ifTrue->dependencies + $this->dependencies,
            ['kind' => 'conditional', 'condition' => $condition, 'ifTrue' => $ifTrue, 'otherwise' => $this],
        );
    }

    /**
     * An empty list denotes an unknown value, including an unavailable input to the selected branch.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $used
     * @return array{}|array{mixed}
     */
    public function value(array $row, array &$used = []): array
    {
        $operation = $this->operation;
        switch ($operation['kind']) {
            case 'stored':
                if (!array_key_exists($this->column, $row)) {
                    return [];
                }
                $used[$this->column] = $row[$this->column];

                return [$row[$this->column]];
            case 'literal':
                return [$this->type->copy($operation['value'])];
            case 'increment':
                $base = $operation['base']->value($row, $used);

                return [] === $base ? [] : [$this->type->increment($base[0], $operation['delta'])];
            case 'comparison':
                $operand = $operation['operand']->value($row, $used);
                if ([] === $operand) {
                    return [];
                }
                $expected = $operation['value'];

                return [
                    $operation['atLeast']
                        ? is_int($operand[0]) && is_int($expected) && $operand[0] >= $expected
                        : $this->type->equivalent($operand[0], $expected),
                ];
            case 'conditional':
                $test = $operation['condition']->value($row, $used);
                if ([] === $test) {
                    return [];
                }

                return (true === $test[0] ? $operation['ifTrue'] : $operation['otherwise'])->value($row, $used);
        }

        throw new \LogicException('Unknown column expression.');
    }

    /**
     * @param \Closure(string): string $quote
     * @param \Closure(string, mixed): string $bind
     * @param \Closure(int): string $bindDelta
     */
    public function sql(\Closure $quote, \Closure $bind, \Closure $bindDelta): string
    {
        $operation = $this->operation;

        return match ($operation['kind']) {
            'stored' => $quote($this->column),
            'literal' => $bind($this->column, $this->type->copy($operation['value'])),
            'increment' => sprintf(
                '(%s + %s)::%s',
                $operation['base']->sql($quote, $bind, $bindDelta),
                $bindDelta($operation['delta']),
                $operation['sqlType'],
            ),
            'comparison' => sprintf(
                '(%s %s %s)',
                $operation['operand']->sql($quote, $bind, $bindDelta),
                $operation['atLeast'] ? '>=' : 'IS NOT DISTINCT FROM',
                $bind($this->column, $this->type->copy($operation['value'])),
            ),
            'conditional' => sprintf(
                'CASE WHEN %s THEN %s ELSE %s END',
                $operation['condition']->sql($quote, $bind, $bindDelta),
                $operation['ifTrue']->sql($quote, $bind, $bindDelta),
                $operation['otherwise']->sql($quote, $bind, $bindDelta),
            ),
        };
    }
}
