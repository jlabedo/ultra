<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedColumn;
use Ultra\Schema\Codec\IntegerCodec;

/**
 * @internal An immutable expression over the stored row.
 *
 * @phpstan-type Operation array{kind: 'stored'}|array{kind: 'literal', value: mixed}
 *     |array{kind: 'increment', base: self, delta: int, sqlType: 'integer'|'bigint'}
 *     |array{kind: 'jsonMerge', base: self, properties: array<array-key, mixed>}
 *     |array{kind: 'jsonIncrement', base: self, key: string, delta: int}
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

    public function mergedWith(array|\stdClass $properties): self
    {
        if (is_array($properties) && array_is_list($properties)) {
            throw new \InvalidArgumentException('Merge properties must represent a JSON object.');
        }
        /** @var array<array-key, mixed>|\stdClass $object The JSONB codec preserves object shape. */
        $object = $this->type->normalize($properties);
        $entries = (array) $object;
        $base = $this;
        if ('jsonMerge' === $this->operation['kind']) {
            $entries = array_replace($this->operation['properties'], $entries);
            $base = $this->operation['base'];
        }

        return new self($this->column, $this->type, $this->dependencies, [
            'kind' => 'jsonMerge',
            'base' => $base,
            'properties' => $entries,
        ]);
    }

    public function withIncrementedKey(string $key, int $delta): self
    {
        // JSON object keys follow the same UTF-8 and NUL rules as JSON strings.
        $this->type->normalize($key);

        $operation = $this->operation;
        if ('jsonMerge' === $operation['kind']) {
            $value = $operation['properties'][$key] ?? null;
            // PHP promotes overflow to float. Leave invalid increments for the row that evaluates them.
            $sum = is_int($value) ? $value + $delta : null;
            if (is_int($sum)) {
                $operation['properties'][$key] = $sum;

                return new self($this->column, $this->type, $this->dependencies, $operation);
            }
        }

        return new self($this->column, $this->type, $this->dependencies, [
            'kind' => 'jsonIncrement',
            'base' => $this,
            'key' => $key,
            'delta' => $delta,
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
            case 'jsonMerge':
            case 'jsonIncrement':
                $base = $operation['base']->value($row, $used);
                if ([] === $base) {
                    return [];
                }
                /** @var array<array-key, mixed>|\stdClass $object The caller supplies an object-valued column. */
                $object = $base[0];
                $entries = (array) $object;
                if ('jsonMerge' === $operation['kind']) {
                    $entries = array_replace($entries, $operation['properties']);
                } else {
                    $key = $operation['key'];
                    $entries[$key] = IntegerCodec::add($entries[$key] ?? null, $operation['delta']);
                }

                return [$this->type->normalize((object) $entries)];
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
     * @param \Closure(string, int|string): string $bindParameter
     */
    public function sql(\Closure $quote, \Closure $bind, \Closure $bindParameter): string
    {
        // A derived table's result cannot shadow an unqualified column of the target row.
        $resultColumn = 'mapped_value';
        for ($suffix = 0; isset($this->dependencies[$resultColumn]); ++$suffix) {
            $resultColumn = 'mapped_value_' . $suffix;
        }

        return $this->scopedSql($quote, $bind, $bindParameter, [], $resultColumn);
    }

    /**
     * @param \Closure(string): string $quote
     * @param \Closure(string, mixed): string $bind
     * @param \Closure(string, int|string): string $bindParameter
     * @param array<int, string> $references
     */
    private function scopedSql(
        \Closure $quote,
        \Closure $bind,
        \Closure $bindParameter,
        array $references,
        string $resultColumn,
    ): string {
        $nodes = [];
        $required = [];
        $shared = [];
        $needed = $this->collectNodes($references, $nodes, $required, $shared);
        $prefix = '';
        $suffix = '';
        foreach (array_intersect_key($nodes, $shared, $needed) as $id => $node) {
            $name = 'mapped_expression_' . count($references);
            $sql = $node->renderSql($quote, $bind, $bindParameter, $references, $resultColumn);
            // OFFSET 0 keeps the expression evaluated once per input row, including lock rechecks.
            $prefix .= "(WITH {$name} AS NOT MATERIALIZED (SELECT {$sql} AS {$resultColumn} OFFSET 0) SELECT ";
            $suffix = " FROM {$name})" . $suffix;
            $references[$id] = "{$name}.{$resultColumn}";
        }

        return $prefix . $this->renderSql($quote, $bind, $bindParameter, $references, $resultColumn) . $suffix;
    }

    /**
     * Only hoist values required on every path. Each CASE branch can share additional values locally.
     *
     * @param array<int, string> $references
     * @param array<int, self> $nodes Expressions in dependency order.
     * @param array<int, array<int, true>> $required
     * @param array<int, true> $shared
     * @return array<int, true>
     */
    private function collectNodes(array $references, array &$nodes, array &$required, array &$shared): array
    {
        $id = spl_object_id($this);
        if (isset($references[$id])) {
            return [];
        }
        if (isset($nodes[$id])) {
            $shared[$id] = true;

            return $required[$id];
        }

        $operation = $this->operation;
        $needed = match ($operation['kind']) {
            'stored', 'literal' => [],
            'increment', 'jsonMerge', 'jsonIncrement' => $operation['base']->collectNodes(
                $references,
                $nodes,
                $required,
                $shared,
            ),
            'comparison' => $operation['operand']->collectNodes($references, $nodes, $required, $shared),
            'conditional' => $operation['condition']->collectNodes($references, $nodes, $required, $shared)
                + array_intersect_key(
                    $operation['ifTrue']->collectNodes($references, $nodes, $required, $shared),
                    $operation['otherwise']->collectNodes($references, $nodes, $required, $shared),
                ),
        };
        $nodes[$id] = $this;

        return $required[$id] = $needed + [$id => true];
    }

    /**
     * @param \Closure(string): string $quote
     * @param \Closure(string, mixed): string $bind
     * @param \Closure(string, int|string): string $bindParameter
     * @param array<int, string> $references
     */
    private function renderSql(
        \Closure $quote,
        \Closure $bind,
        \Closure $bindParameter,
        array $references,
        string $resultColumn,
    ): string {
        $reference = $references[spl_object_id($this)] ?? null;
        if (null !== $reference) {
            return $reference;
        }

        $operation = $this->operation;

        if ('jsonIncrement' === $operation['kind']) {
            $base = $operation['base'];
            $document = $references[spl_object_id($base)] ?? null;
            if ('stored' === $base->operation['kind']) {
                $document ??= $quote($base->column);
            }

            $source = $document ?? 'operand.doc';
            $pathKey = $bindParameter('?::text', $operation['key']);
            $readKey = $bindParameter('?::text', $operation['key']);
            $delta = $bindParameter('?::bigint', $operation['delta']);
            // JSON text retains quotes on strings. A missing key must also fail the integer cast.
            $counter = "COALESCE(({$source} -> {$readKey})::text, 'null')::bigint";
            $increment = "jsonb_set({$source}, ARRAY[{$pathKey}], to_jsonb({$counter} + {$delta}))";
            if (null !== $document) {
                return $increment;
            }

            // Bind the FROM operand after the SELECT list and evaluate the composed document once.
            $input = $base->renderSql($quote, $bind, $bindParameter, $references, $resultColumn);

            return "(SELECT {$increment} FROM (SELECT {$input} AS doc OFFSET 0) AS operand)";
        }

        return match ($operation['kind']) {
            'stored' => $quote($this->column),
            'literal' => $bind($this->column, $this->type->copy($operation['value'])),
            'increment' => sprintf(
                '(%s + %s)::%s',
                $operation['base']->renderSql($quote, $bind, $bindParameter, $references, $resultColumn),
                $bindParameter('?::bigint', $operation['delta']),
                $operation['sqlType'],
            ),
            'jsonMerge' => sprintf(
                '(%s || %s)',
                $operation['base']->renderSql($quote, $bind, $bindParameter, $references, $resultColumn),
                $bind($this->column, (object) $operation['properties']),
            ),
            'comparison' => sprintf(
                '(%s %s %s)',
                $operation['operand']->renderSql($quote, $bind, $bindParameter, $references, $resultColumn),
                $operation['atLeast'] ? '>=' : 'IS NOT DISTINCT FROM',
                $bind($this->column, $this->type->copy($operation['value'])),
            ),
            'conditional' => sprintf(
                'CASE WHEN %s THEN %s ELSE %s END',
                $operation['condition']->renderSql($quote, $bind, $bindParameter, $references, $resultColumn),
                $operation['ifTrue']->scopedSql($quote, $bind, $bindParameter, $references, $resultColumn),
                $operation['otherwise']->scopedSql($quote, $bind, $bindParameter, $references, $resultColumn),
            ),
        };
    }
}
