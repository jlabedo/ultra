<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Column;
use Ultra\MappedTable\ColumnOperation;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\PostgresExpression;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;

/**
 * @internal An immutable expression over the stored row.
 *
 * @phpstan-type JsonEdit array{kind: 'jsonList', base: self, action: 'append'|'add'|'remove', item: mixed}
 *     |array{kind: 'jsonMerge', base: self, properties: JsonProperties}
 *     |array{kind: 'jsonIncrement', base: self, key: string, delta: int}
 * @phpstan-type Operation array{kind: 'stored'}|array{kind: 'literal', value: mixed}|JsonEdit
 *     |array{kind: 'increment', base: self, delta: int, sqlType: 'integer'|'bigint'}
 *     |array{kind: 'copy', source: self}
 *     |array{kind: 'application', methods: ColumnOperationMethods, operands: list<self>, sql: PostgresExpression}
 *     |array{kind: 'comparison', operand: self, expected: self, operator: Comparison}
 *     |array{kind: 'logical', operator: 'all'|'any'|'not', operands: non-empty-list<self>}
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

    private function isStored(): bool
    {
        return 'stored' === $this->operation['kind'];
    }

    /** Relative updates can use the adapter's batched increment path. */
    public function relativeIncrement(): ?int
    {
        return 'increment' === $this->operation['kind'] && $this->operation['base']->isStored()
            ? $this->operation['delta']
            : null;
    }

    public static function literal(string $column, MappedColumn $type, mixed $value): self
    {
        return new self($column, $type, [], ['kind' => 'literal', 'value' => $value]);
    }

    /**
     * Fold a complete assignment only when all its inputs are known. A failed
     * evaluation must stay lazy because the update may match no row.
     * @param array<string, mixed> $known
     * @return array{}|array{mixed} An empty list distinguishes an unknown result from SQL null.
     */
    public function knownValue(array $known = []): array
    {
        if ('literal' === $this->operation['kind']) {
            return $this->literalValue();
        }
        foreach ($this->dependencies as $name => $_) {
            if (!array_key_exists($name, $known)) {
                return [];
            }
        }
        $seen = [];
        if (!$this->canFold($seen)) {
            return [];
        }
        // A known JSON document may keep growing. Share its prefix until an operation needs its contents.
        $op = $this->operation;
        if ('jsonList' === $op['kind']) {
            if ('append' === $op['action'] && $op['base']->isStored()) {
                return self::append($known[$this->column], $op['item']);
            }
        } elseif ('jsonMerge' === $op['kind'] || 'jsonIncrement' === $op['kind']) {
            if ($op['base']->isStored()) {
                $base = $known[$this->column];
                if (null === $base && 'jsonMerge' === $op['kind']) {
                    return [null];
                }
                $properties = JsonProperties::fromValue($base);
                $result = 'jsonMerge' === $op['kind']
                    ? $properties?->merge($op['properties'])
                    : $properties?->increment($op['key'], $op['delta']);
                if (null === $result) {
                    return [];
                }
                return [$result];
            }
        }
        try {
            return $this->value($known);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{}|array{mixed} */
    private static function append(mixed $base, mixed $item): array
    {
        $base ??= [];
        if (is_array($base) && array_is_list($base)) {
            $base = AppendSequence::fromList($base);
        }
        if (!$base instanceof AppendSequence) {
            return [];
        }
        return [AppendSequence::join($base, $item)];
    }

    /** Resolve a deferred journal value before evaluation or copying it out of the buffer. */
    public static function materialize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof AppendSequence => $value->appendTo(),
            $value instanceof JsonProperties => (object) $value->values(),
            default => $value,
        };
    }

    /**
     * PostgreSQL can transform an input before use, for example by rounding a timestamp.
     * Check shared operands once, including literals from earlier edits in RowChanges.
     * @param array<int, true> $seen
     */
    private function canFold(array &$seen): bool
    {
        $id = spl_object_id($this);
        if (isset($seen[$id])) {
            return true;
        }
        if (!$this->type->canMerge || $this->type->hasExplicitCollation) {
            return false;
        }
        $seen[$id] = true;
        foreach ($this->inputs() as $input) {
            if (!$input->canFold($seen)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{}|array{mixed} */
    private function literalValue(): array
    {
        if ('literal' !== $this->operation['kind']) {
            return [];
        }
        return [$this->type->copy($this->operation['value'])];
    }

    /**
     * Resolve references now, before later edits can change the expressions they name.
     * @param \Closure(string): self $read
     * @param \SplObjectStorage<ColumnOperation, self|null>|null $bound
     */
    public static function bindOperation(
        string $target,
        MappedRowSetMetadata $mapping,
        ColumnOperation|Column|BuiltinOperation $operation,
        \Closure $read,
        ?\SplObjectStorage $bound = null,
    ): self {
        $type = $mapping->column($target);
        if ($operation instanceof BuiltinOperation) {
            return $operation->bind($mapping, $target, $read($target));
        }
        if ($operation instanceof Column) {
            $source = self::reference($target, $mapping, $operation, $read);

            // A copy must retain the target type, even when subsequent edits increment it.
            return new self($target, $type, $source->dependencies, ['kind' => 'copy', 'source' => $source]);
        }

        // Preserve shared subexpressions within this snapshot. Null marks a node being bound.
        $bound ??= new \SplObjectStorage();
        /** @var \SplObjectStorage<ColumnOperation, self|null> $bound */
        if ($bound->offsetExists($operation)) {
            return $bound[$operation] ?? throw new \InvalidArgumentException('Recursive column operation.');
        }
        $bound[$operation] = null;
        $inputs = $operation->operands($target);
        $operands = [];
        $dependencies = [];
        foreach ($inputs as $input) {
            $operand = match (true) {
                $input instanceof Column => $read($input->name),
                $input instanceof ColumnOperation, $input instanceof BuiltinOperation => self::bindOperation(
                    $target,
                    $mapping,
                    $input,
                    $read,
                    $bound,
                ),
                default => self::literal($target, $type, $mapping->normalizeValue($target, $input)),
            };
            $operands[] = $operand;
            $dependencies += $operand->dependencies;
        }

        $methods = new ColumnOperationMethods($operation, $target, $inputs);
        $application = self::application($methods, $target, $type, $dependencies, $operands);
        if (null !== $methods->merge && !$operands[0]->isStored()) {
            $application = $application->mergeAfter($operands[0]) ?? $application;
        }
        return $bound[$operation] = $application;
    }

    /**
     * @param array<string, true> $dependencies
     * @param list<self> $operands
     */
    private static function application(
        ColumnOperationMethods $methods,
        string $target,
        MappedColumn $type,
        array $dependencies,
        array $operands,
    ): self {
        $sql = ($methods->postgres)(array_map(PostgresExpression::operand(...), array_keys($operands)));
        $used = array_fill_keys($sql->positions, true);
        if (count($used) !== count($operands) || [] !== array_diff_key($operands, $used)) {
            throw new \InvalidArgumentException('SQL must use exactly the declared column operands.');
        }

        return new self($target, $type, $dependencies, [
            'kind' => 'application',
            'methods' => $methods,
            'operands' => $operands,
            'sql' => $sql,
        ]);
    }

    /** @internal Only direct operations on the same target can combine across instructions. */
    public function mergeAfter(self $previous): ?self
    {
        if ($previous->column !== $this->column) {
            return null;
        }
        $first = $previous->operation;
        $next = $this->operation;
        if ('jsonList' === $next['kind'] || 'jsonMerge' === $next['kind'] || 'jsonIncrement' === $next['kind']) {
            return $next['base']->isStored() ? $previous->mergeJson($next) : null;
        }
        if (
            'application' !== $next['kind']
            || 'application' !== $first['kind']
            || $first['methods']->class !== $next['methods']->class
            || null === $first['methods']->merge
            || null === $next['methods']->merge
        ) {
            return null;
        }
        $base = $first['operands'][0];
        $input = $next['operands'][0];
        if (!$base->isStored() || $input !== $previous && !$input->isStored()) {
            return null;
        }

        $earlier = self::arguments($first['operands']);
        $later = self::arguments($next['operands']);
        if (null === $earlier || null === $later) {
            return null;
        }

        $merged = ($next['methods']->merge)($earlier, $later);
        if (null === $merged) {
            return null;
        }
        if (!array_is_list($merged)) {
            throw new \InvalidArgumentException('Merged column arguments must be a list of literals.');
        }
        $operands = [$base];
        foreach ($merged as $value) {
            $operands[] = self::literal($this->column, $this->type, $this->type->normalize($value));
        }

        return self::application($next['methods'], $this->column, $this->type, $base->dependencies, $operands);
    }

    /**
     * @param list<self> $operands
     * @return list<mixed>|null
     */
    private static function arguments(array $operands): ?array
    {
        $arguments = [];
        foreach (array_slice($operands, 1) as $operand) {
            $literal = $operand->literalValue();
            if ([] === $literal) {
                return null;
            }
            $arguments[] = $literal[0];
        }
        return $arguments;
    }

    /** @param \Closure(string): self $read */
    public static function reference(
        string $target,
        MappedRowSetMetadata $mapping,
        Column $reference,
        \Closure $read,
    ): self {
        $to = $mapping->column($target);
        $from = $mapping->column($reference->name);
        if (
            !($to->codec instanceof IntegerCodec && $from->codec instanceof IntegerCodec)
            && !($to->codec instanceof TextCodec && $from->codec instanceof TextCodec)
            && ($to->sqlType !== $from->sqlType || get_debug_type($to->codec) !== get_debug_type($from->codec))
        ) {
            throw new \InvalidArgumentException(sprintf(
                'Incompatible column reference from "%s" to "%s".',
                $reference->name,
                $target,
            ));
        }

        return $read($reference->name);
    }

    public function incrementedBy(int $delta): self
    {
        $base = $this;
        if ('increment' === $this->operation['kind']) {
            $sum = Increment::combine($this->operation['delta'], $delta);
            if (null !== $sum) {
                $base = $this->operation['base'];
                $delta = $sum;
            }
        }
        $codec = $this->type->codec;
        if (!$codec instanceof IntegerCodec) {
            throw new \LogicException('An increment expression requires the built-in integer codec.');
        }

        return new self($this->column, $this->type, $this->dependencies, [
            'kind' => 'increment',
            'base' => $base,
            'delta' => $delta,
            'sqlType' => $codec->int32 ? 'integer' : 'bigint',
        ]);
    }

    /** @param 'append'|'add'|'remove' $action */
    public function withListEdit(string $action, mixed $value): self
    {
        // Normalize as a list element, including nested arrays and JSON null.
        /** @var array{mixed} $list */
        $list = $this->type->normalize([$value]);

        return $this->withJsonEdit([
            'kind' => 'jsonList',
            'base' => $this,
            'action' => $action,
            'item' => $list[0],
        ]);
    }

    public function mergedWith(array|\stdClass $properties): self
    {
        if (is_array($properties) && array_is_list($properties)) {
            throw new \InvalidArgumentException('Merge properties must represent a JSON object.');
        }
        /** @var array<array-key, mixed>|\stdClass $object The JSONB codec preserves object shape. */
        $object = $this->type->normalize($properties);
        return $this->withJsonEdit([
            'kind' => 'jsonMerge',
            'base' => $this,
            'properties' => new JsonProperties((array) $object),
        ]);
    }

    public function withIncrementedKey(string $key, int $delta): self
    {
        // JSON object keys follow the same UTF-8 and NUL rules as JSON strings.
        $this->type->normalize($key);

        return $this->withJsonEdit(['kind' => 'jsonIncrement', 'base' => $this, 'key' => $key, 'delta' => $delta]);
    }

    /** @param JsonEdit $edit */
    private function withJsonEdit(array $edit): self
    {
        return $this->mergeJson($edit) ?? new self($this->column, $this->type, $this->dependencies, $edit);
    }

    /** @param JsonEdit $next */
    private function mergeJson(array $next): ?self
    {
        $op = $this->operation;
        if ('jsonList' === $next['kind']) {
            if ('append' !== $next['action'] || 'jsonList' !== $op['kind'] || 'append' !== $op['action']) {
                return null;
            }
            $op['item'] = AppendSequence::join($op['item'], $next['item']);
        } elseif ('jsonMerge' === $next['kind']) {
            if ('jsonMerge' !== $op['kind']) {
                return null;
            }
            $op['properties'] = $op['properties']->merge($next['properties']);
        } elseif ('jsonIncrement' === $op['kind'] && $op['key'] === $next['key']) {
            $sum = Increment::combine($op['delta'], $next['delta']);
            if (null === $sum) {
                return null;
            }
            $op['delta'] = $sum;
        } elseif ('jsonMerge' === $op['kind']) {
            $properties = $op['properties']->increment($next['key'], $next['delta']);
            if (null === $properties) {
                return null;
            }
            $op['properties'] = $properties;
        } else {
            return null;
        }

        return new self($this->column, $this->type, $this->dependencies, $op);
    }

    public function comparedTo(mixed $value, Comparison $operator): self
    {
        static $boolean = new MappedColumn(false, new BooleanCodec(), 'boolean');
        $expected = $value instanceof self ? $value : self::literal($this->column, $this->type, $value);
        return new self($this->column, $boolean, $this->dependencies + $expected->dependencies, [
            'kind' => 'comparison',
            'operand' => $this,
            'expected' => $expected,
            'operator' => $operator,
        ]);
    }

    /**
     * @param 'all'|'any'|'not' $operator
     * @param non-empty-list<self> $operands
     */
    public static function logical(string $operator, array $operands): self
    {
        $first = $operands[0];
        $dependencies = [];
        foreach ($operands as $operand) {
            $dependencies += $operand->dependencies;
        }
        return new self($first->column, $first->type, $dependencies, [
            'kind' => 'logical',
            'operator' => $operator,
            'operands' => $operands,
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
     * @return array{}|array{mixed}
     */
    public function value(array $row, bool $creating = false): array
    {
        $cache = [];
        $result = $this->cachedValue($row, $creating, $cache);
        if ([] !== $result && (null === $result[0] || $this->type->codec instanceof TextCodec)) {
            return [$this->type->normalize($result[0])];
        }
        return $result;
    }

    /** SQL checks nullability and text length on assignment. Integer casts apply to every intermediate result. */
    private function intermediateValue(mixed $value): mixed
    {
        if (null === $value || is_string($value) && $this->type->codec instanceof TextCodec) {
            return $value;
        }
        return $this->type->normalize($value);
    }

    /**
     * The predicate and its selected branch can share an entire preceding expression.
     *
     * @param array<string, mixed> $row
     * @param array<int, array{}|array{mixed}> $cache
     * @return array{}|array{mixed}
     */
    private function cachedValue(array $row, bool $creating, array &$cache): array
    {
        $id = spl_object_id($this);
        if (isset($cache[$id])) {
            return $cache[$id];
        }
        $result = $this->evaluate($row, $creating, $cache);
        $cache[$id] = $result;

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{}|array{mixed}> $cache
     * @return array{}|array{mixed}
     */
    private function evaluate(array $row, bool $creating, array &$cache): array
    {
        $operation = $this->operation;
        switch ($operation['kind']) {
            case 'stored':
                if (!array_key_exists($this->column, $row)) {
                    return [];
                }

                return [self::materialize($row[$this->column])];
            case 'literal':
                return [$this->type->copy($operation['value'])];
            case 'increment':
                $base = $operation['base']->cachedValue($row, $creating, $cache);

                if ([] === $base && !$creating) {
                    return [];
                }
                if ([null] === $base) {
                    return [null];
                }
                return [$this->type->increment([] === $base ? 0 : $base[0], $operation['delta'])];
            case 'jsonList':
                $base = $operation['base']->cachedValue($row, $creating, $cache);
                if ([] === $base && !$creating) {
                    return [];
                }
                $list = $base[0] ?? [];
                if (!is_array($list) || !array_is_list($list)) {
                    throw new \InvalidArgumentException('JSON list edits require an array.');
                }
                $item = $operation['item'];
                if ($item instanceof AppendSequence) {
                    return [$this->type->copy($item->appendTo($list))];
                }
                $matches = fn(mixed $entry): bool => $this->type->equivalent($entry, $item);
                if ('remove' === $operation['action']) {
                    $list = array_values(array_filter($list, static fn(mixed $entry): bool => !$matches($entry)));
                } elseif ('append' === $operation['action'] || !array_any($list, $matches)) {
                    $list[] = $item;
                }

                return [$this->type->copy($list)];
            case 'jsonMerge':
            case 'jsonIncrement':
                $base = $operation['base']->cachedValue($row, $creating, $cache);
                if ([] === $base && !$creating) {
                    return [];
                }
                if ([null] === $base && 'jsonMerge' === $operation['kind']) {
                    // SQL NULL || jsonb stays NULL. Only an unset insert operand starts a new object.
                    return [null];
                }
                if ([] === $base && 'jsonIncrement' === $operation['kind']) {
                    throw new \LogicException('This column expression requires an update of an existing row.');
                }
                /** @var array<array-key, mixed>|\stdClass $object An initial merge creates a fresh object. */
                $object = $base[0] ?? [];
                $entries = (array) $object;
                if ('jsonMerge' === $operation['kind']) {
                    $entries = array_replace($entries, $operation['properties']->values());
                } else {
                    $key = $operation['key'];
                    $entries[$key] = IntegerCodec::add($entries[$key] ?? null, $operation['delta']);
                }

                return [$this->type->normalize((object) $entries)];
            case 'copy':
                $value = $operation['source']->cachedValue($row, $creating, $cache);
                if ([] === $value) {
                    return $this->unavailableOperand($creating);
                }
                return [$this->intermediateValue($value[0])];
            case 'application':
                $values = [];
                foreach ($operation['operands'] as $input) {
                    $value = $input->cachedValue($row, $creating, $cache);
                    if ([] === $value) {
                        return $this->unavailableOperand($creating);
                    }
                    $values[] = null === $value[0] ? null : $input->type->copy($value[0]);
                }
                return [$this->intermediateValue(($operation['methods']->evaluate)($values))];
            case 'comparison':
                $operand = $operation['operand']->cachedValue($row, $creating, $cache);
                if ([] === $operand) {
                    return [];
                }
                $expected = $operation['expected']->cachedValue($row, $creating, $cache);
                if ([] === $expected) {
                    return [];
                }

                return [$operation['operator']->matches($operation['operand']->type, $operand[0], $expected[0])];
            case 'logical':
                if ('not' === $operation['operator']) {
                    $test = $operation['operands'][0]->cachedValue($row, $creating, $cache);
                    return [] === $test ? [] : [!$test[0]];
                }

                // A missing operand is unknown unless another test settles the group.
                $decisive = 'any' === $operation['operator'];
                $unknown = false;
                foreach ($operation['operands'] as $condition) {
                    $test = $condition->cachedValue($row, $creating, $cache);
                    if ([] === $test) {
                        $unknown = true;
                    } elseif ($decisive === $test[0]) {
                        return [$decisive];
                    }
                }
                return $unknown ? [] : [!$decisive];
            case 'conditional':
                $test = $operation['condition']->cachedValue($row, $creating, $cache);
                if ([] === $test && !$creating) {
                    return [];
                }

                $selected = true === ($test[0] ?? false) ? $operation['ifTrue'] : $operation['otherwise'];
                $result = $selected->cachedValue($row, $creating, $cache);
                // A skipped first increment still needs a valid insert candidate.
                if (
                    [] === $result
                    && $creating
                    && !$this->type->hasDefault
                    && 'increment' === $operation['ifTrue']->operation['kind']
                ) {
                    return [0];
                }

                return $result;
        }

        throw new \LogicException('Unknown column expression.');
    }

    /** @return array{} */
    private function unavailableOperand(bool $creating): array
    {
        if ($creating) {
            throw new \LogicException(sprintf(
                'The insert expression for "%s" needs an initialized operand. Supply it before use or in onInsert.',
                $this->column,
            ));
        }

        return [];
    }

    /**
     * @param \Closure(string): string $quote
     * @param \Closure(string, mixed): string $bind
     * @param \Closure(string, int|string): string $bindParameter
     */
    public function sql(\Closure $quote, \Closure $bind, \Closure $bindParameter): string
    {
        return $this->scopedSql(new ExpressionSql($quote, $bind, $bindParameter, $this->dependencies), []);
    }

    /** @param array<int, string> $references */
    private function scopedSql(ExpressionSql $context, array $references): string
    {
        $nodes = [];
        $shared = [];
        $safe = [];
        $this->collectNodes($references, $nodes, $shared, $safe);
        if ([] === $shared) {
            return $this->renderSql($context, $references);
        }
        $needed = $safe;
        $fallible = array_diff_key($shared, $safe);
        if ([] !== $fallible) {
            $required = [];
            $needed += $this->requiredNodes($fallible, $references, $required);
        }
        $resultColumn = $context->resultColumn;
        $prefix = '';
        $suffix = '';
        foreach (array_intersect_key($nodes, $shared, $needed) as $id => $node) {
            $name = 'mapped_expression_' . count($references);
            $sql = $node->renderSql($context, $references);
            // OFFSET 0 keeps the expression evaluated once per input row, including lock rechecks.
            $prefix .= "(WITH {$name} AS NOT MATERIALIZED (SELECT {$sql} AS {$resultColumn} OFFSET 0) SELECT ";
            $suffix = " FROM {$name})" . $suffix;
            $references[$id] = "{$name}.{$resultColumn}";
        }

        return $prefix . $this->renderSql($context, $references) . $suffix;
    }

    /**
     * Find repeated nodes in dependency order. A copy, comparison or choice between
     * safe operands can be shared across CASE branches, even if a branch skips it.
     * Casts that narrow integers, arithmetic and user code must stay lazy.
     *
     * @param array<int, string> $references
     * @param array<int, self> $nodes
     * @param array<int, true> $shared
     * @param array<int, true> $safe
     */
    private function collectNodes(array $references, array &$nodes, array &$shared, array &$safe): bool
    {
        $id = spl_object_id($this);
        if ($this->isStored() || isset($references[$id])) {
            return true;
        }
        if (isset($nodes[$id])) {
            $shared[$id] = true;

            return isset($safe[$id]);
        }

        $op = $this->operation;
        $canShare = match ($op['kind']) {
            'stored', 'literal', 'comparison', 'logical', 'conditional' => true,
            'copy' => !$this->type->codec instanceof IntegerCodec
                || !$this->type->codec->int32
                || $op['source']->type->codec instanceof IntegerCodec && $op['source']->type->codec->int32,
            default => false,
        };
        foreach ($this->inputs() as $input) {
            $canShare = $input->collectNodes($references, $nodes, $shared, $safe) && $canShare;
        }
        if ($canShare) {
            $safe[$id] = true;
        }
        $nodes[$id] = $this;

        return $canShare;
    }

    /** @return list<self> */
    private function inputs(): array
    {
        $op = $this->operation;
        return match ($op['kind']) {
            'stored', 'literal' => [],
            'increment', 'jsonList', 'jsonMerge', 'jsonIncrement' => [$op['base']],
            'copy' => [$op['source']],
            'application' => array_map(static fn(int $i): self => $op['operands'][$i], $op['sql']->positions),
            'comparison' => [$op['operand'], $op['expected']],
            'logical' => $op['operands'],
            'conditional' => [$op['condition'], $op['ifTrue'], $op['otherwise']],
        };
    }

    /**
     * Only cache shared nodes reached on every path. Each CASE branch can share
     * additional results locally without evaluating an unused expression.
     *
     * @param array<int, true> $shared
     * @param array<int, string> $references
     * @param array<int, array<int, true>> $required
     * @return array<int, true>
     */
    private function requiredNodes(array $shared, array $references, array &$required): array
    {
        $id = spl_object_id($this);
        if ($this->isStored() || isset($references[$id])) {
            return [];
        }
        if (isset($required[$id])) {
            return $required[$id];
        }
        $op = $this->operation;
        $needed = isset($shared[$id]) ? [$id => true] : [];
        if ('conditional' === $op['kind']) {
            $needed += $op['condition']->requiredNodes($shared, $references, $required);
            $needed += array_intersect_key(
                $op['ifTrue']->requiredNodes($shared, $references, $required),
                $op['otherwise']->requiredNodes($shared, $references, $required),
            );
        } else {
            foreach ($this->inputs() as $input) {
                $needed += $input->requiredNodes($shared, $references, $required);
            }
        }

        return $required[$id] = $needed;
    }

    /** @param array<int, string> $references */
    private function renderSql(ExpressionSql $context, array $references, bool $computedInput = false): string
    {
        $context->visit();
        $reference = $references[spl_object_id($this)] ?? null;
        if (null !== $reference) {
            return $reference;
        }

        $operation = $this->operation;

        if ('literal' === $operation['kind']) {
            $value = ($context->bind)($this->column, $this->type->copy($operation['value']));
            // Otherwise PostgreSQL can fold arithmetic constants in an unused CASE branch.
            return $computedInput ? "(SELECT {$value} OFFSET 0)" : $value;
        }

        if ('jsonList' === $operation['kind']) {
            $input = $operation['base']->renderSql($context, $references);
            $value = $operation['item'];
            $item = ($context->bind)($this->column, $value instanceof AppendSequence ? $value->appendTo() : [$value]);
            // Compare complete elements. JSONB containment would also match partial objects.
            $edit = match ($operation['action']) {
                'append' => 'CASE WHEN jsonb_array_length(doc) >= 0 THEN doc || item END',
                'add'
                    => 'CASE WHEN EXISTS (SELECT FROM jsonb_array_elements(doc) AS e(v) WHERE v = item -> 0) THEN doc ELSE doc || item END',
                'remove'
                    => "(SELECT COALESCE(jsonb_agg(v ORDER BY pos), '[]'::jsonb) FROM jsonb_array_elements(doc) WITH ORDINALITY AS e(v, pos) WHERE v <> item -> 0)",
            };

            return "(SELECT {$edit} FROM (SELECT COALESCE({$input}, '[]'::jsonb) AS doc, {$item} AS item OFFSET 0) AS operand)";
        }

        if ('jsonIncrement' === $operation['kind']) {
            $base = $operation['base'];
            $document = $references[spl_object_id($base)] ?? null;
            if ('stored' === $base->operation['kind']) {
                $document ??= ($context->quote)($base->column);
            }

            $source = $document ?? 'operand.doc';
            $pathKey = ($context->bindParameter)('?::text', $operation['key']);
            $readKey = ($context->bindParameter)('?::text', $operation['key']);
            $delta = ($context->bindParameter)('?::bigint', $operation['delta']);
            // JSON text retains quotes on strings. A missing key must also fail the integer cast.
            $counter = "COALESCE(({$source} -> {$readKey})::text, 'null')::bigint";
            $increment = "jsonb_set({$source}, ARRAY[{$pathKey}], to_jsonb({$counter} + {$delta}))";
            if (null !== $document) {
                return $increment;
            }

            // Bind the FROM operand after the SELECT list and evaluate the composed document once.
            $input = $base->renderSql($context, $references);

            return "(SELECT {$increment} FROM (SELECT {$input} AS doc OFFSET 0) AS operand)";
        }

        if ('increment' === $operation['kind']) {
            $result = $operation['base']->renderSql($context, $references, computedInput: true);
            $parameter = ($context->bindParameter)('?::bigint', $operation['delta']);
            return "({$result} + {$parameter})::{$operation['sqlType']}";
        }

        return match ($operation['kind']) {
            'stored' => ($context->quote)($this->column),
            'jsonMerge' => sprintf(
                '(%s || %s)',
                $operation['base']->renderSql($context, $references),
                ($context->bind)($this->column, (object) $operation['properties']->values()),
            ),
            'copy' => $this->typedResult($operation['source']->renderSql($context, $references, computedInput: true)),
            'application'
                => $this->typedResult($operation['sql']->sql(static fn(int $i): string => $operation['operands'][$i]->renderSql(
                $context,
                $references,
                computedInput: true,
            ))),
            'comparison' => sprintf(
                '(%s %s %s)',
                $operation['operand']->renderSql($context, $references),
                $operation['operator']->value,
                $operation['expected']->renderSql($context, $references),
            ),
            // An ordered comparison against SQL NULL is false in a row condition.
            'logical' => 'not' === $operation['operator']
                ? '(' . $operation['operands'][0]->renderSql($context, $references) . ' IS NOT TRUE)'
                : '(' . implode('all' === $operation['operator'] ? ' AND ' : ' OR ', array_map(
                    static fn(self $condition): string => $condition->renderSql($context, $references),
                    $operation['operands'],
                )) . ')',
            'conditional' => sprintf(
                'CASE WHEN %s THEN %s ELSE %s END',
                $operation['condition']->renderSql($context, $references),
                $operation['ifTrue']->scopedSql($context, $references),
                $operation['otherwise']->scopedSql($context, $references),
            ),
        };
    }

    /** Subsequent arithmetic must see the destination width before PostgreSQL assigns the final row. */
    private function typedResult(string $sql): string
    {
        $codec = $this->type->codec;
        if (!$codec instanceof IntegerCodec) {
            return $sql;
        }

        return $codec->int32 ? "({$sql})::integer" : "({$sql})::bigint";
    }
}
