<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSetMetadata;

/**
 * @internal Compose one simultaneous SET list. Every input comes from the immutable
 * previous write, never from another assignment being built in this pass.
 */
final class BatchedAssignments
{
    /** @var array<string, mixed> */
    private array $sets;
    /** @var array<string, int> */
    private array $increments;
    /** @var array<string, ColumnExpression> */
    private array $expressions;
    /** @var array<string, mixed> */
    private array $initial;
    /** @var array<string, mixed>|null Creation inputs, including only the defaults needed so far. */
    private ?array $candidate = null;

    public function __construct(
        private readonly RowUpdatePlan $previous,
        private readonly MappedRowSetMetadata $mapping,
    ) {
        $this->sets = $previous->setColumns;
        $this->increments = $previous->increments;
        $this->expressions = $previous->expressions;
        $this->initial = $previous->initialValues;
    }

    public function merge(RowUpdatePlan $next): ?RowUpdatePlan
    {
        foreach ($next->setColumns as $name => $value) {
            if (!$this->canAssign($name)) {
                return null;
            }
            $this->assign($name, $value);
        }
        foreach ($next->expressions as $name => $expression) {
            if (!$this->apply($name, $expression)) {
                return null;
            }
        }
        foreach ($next->increments as $name => $delta) {
            if (!$this->increment($name, $delta)) {
                return null;
            }
        }

        return $this->previous->withOperations($this->sets, $this->increments, $this->expressions, $this->initial);
    }

    /** Supplying a previously omitted value must not suppress a database default. */
    private function canAssign(string $name): bool
    {
        $type = $this->mapping->columns[$name];
        return (
            $type->canMerge
            && (
                RowUpdatePlan::MODE_UPDATE === $this->previous->mode
                || !$type->hasDefault
                || $this->previous->supplies($name)
                || !in_array($name, $this->mapping->insertChecks, true)
            )
        );
    }

    private function assign(string $name, mixed $value): void
    {
        $this->sets[$name] = $value;
        if ([] !== $this->increments || [] !== $this->expressions || [] !== $this->initial) {
            unset($this->increments[$name], $this->expressions[$name], $this->initial[$name]);
        }
    }

    private function apply(string $name, ColumnExpression $expression): bool
    {
        $delta = $expression->relativeIncrement();
        if (null !== $delta) {
            return $this->increment($name, $delta);
        }
        if (!$this->canAssign($name)) {
            return false;
        }
        $insert = RowUpdatePlan::MODE_INSERT === $this->previous->mode;
        $value = $insert ? $this->creationValue($expression) : $expression->knownValue($this->previous->setColumns);
        if ([] !== $value) {
            $this->assign($name, $value[0]);
            return true;
        }
        if ($insert) {
            return false;
        }

        $combined = $this->compose($name, $expression);
        if (null === $combined) {
            return false;
        }
        if (RowUpdatePlan::MODE_UPSERT === $this->previous->mode) {
            $created = $this->creationValue($expression);
            if ([] === $created) {
                return false;
            }
            $this->initial[$name] = $created[0];
        }
        if (array_key_exists($name, $this->sets) || isset($this->increments[$name])) {
            unset($this->sets[$name], $this->increments[$name]);
        }
        $this->expressions[$name] = $combined;
        return true;
    }

    /** @return array{}|array{mixed} */
    private function creationValue(ColumnExpression $expression): array
    {
        $this->candidate ??=
            $this->previous->setColumns
            + $this->previous->initialValues
            + $this->previous->increments
            + $this->previous->key->values;
        foreach ($expression->dependencies as $name => $_) {
            if (array_key_exists($name, $this->candidate)) {
                continue;
            }
            $default = $this->mapping->knownDefault($name);
            if ([] === $default) {
                return [];
            }
            $this->candidate[$name] = $default[0];
        }
        return $expression->knownValue($this->candidate);
    }

    /** Reuse an expression only if it would see the same inputs in a simultaneous SQL SET list. */
    private function compose(string $target, ColumnExpression $next): ?ColumnExpression
    {
        $previous = $this->previous;
        foreach ($next->dependencies as $name => $_) {
            if (
                array_key_exists($name, $previous->setColumns)
                || isset($previous->increments[$name])
                || isset($previous->expressions[$name])
            ) {
                return isset($previous->expressions[$target])
                    ? $next->mergeAfter($previous->expressions[$target])
                    : null;
            }
        }
        return $next;
    }

    private function increment(string $name, int $delta): bool
    {
        $type = $this->mapping->columns[$name];
        if (!$type->canMerge) {
            return false;
        }
        $previous = $this->previous;
        if (RowUpdatePlan::MODE_INSERT === $previous->mode || isset($previous->setColumns[$name])) {
            $base =
                $previous->setColumns[$name]
                ?? $previous->increments[$name]
                ?? $this->mapping->knownDefault($name)[0]
                ?? null;
            $value = self::incrementValue($type, $base, $delta);
            if (null === $value) {
                return false;
            }
            $this->assign($name, $value);
            return true;
        }

        $prior = $previous->increments[$name] ?? ($previous->expressions[$name] ?? null)?->relativeIncrement();
        if (null === $prior && isset($previous->expressions[$name])) {
            return false;
        }
        $sum = null === $prior ? $delta : Increment::combine($prior, $delta);
        if (null === $sum) {
            return false;
        }
        if (RowUpdatePlan::MODE_UPSERT === $previous->mode) {
            // A valid conflict update can still overflow on the creation branch.
            $base = $previous->initialValues[$name] ?? $prior ?? $this->mapping->knownDefault($name)[0] ?? null;
            $created = self::incrementValue($type, $base, $delta);
            if (null === $created) {
                return false;
            }
            if ($created !== $sum) {
                $this->initial[$name] = $created;
                $this->expressions[$name] = $this->mapping->storedColumn($name)->incrementedBy($sum);
                return true;
            }
            unset($this->initial[$name], $this->expressions[$name]);
        }
        $this->increments[$name] = $sum;
        return true;
    }

    private static function incrementValue(MappedColumn $column, mixed $base, int $delta): ?int
    {
        if (!is_int($base) || !$column->fitsInteger($base)) {
            return null;
        }
        try {
            return $column->increment($base, $delta);
        } catch (\InvalidArgumentException|\OverflowException) {
            return null;
        }
    }
}
