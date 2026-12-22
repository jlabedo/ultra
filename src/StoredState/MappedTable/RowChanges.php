<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\BuiltinOperation;

/** Ordered expressions within a single insert, upsert or update. */
final class RowChanges
{
    private ?self $previous = null;

    /** @var array{string, mixed, ?RowCondition} */
    private array $edit;

    /** @internal */
    public function isEmpty(): bool
    {
        return null === $this->previous;
    }

    /**
     * @internal
     * @return list<array{string, mixed, ?RowCondition}>
     */
    public function edits(): array
    {
        $edits = [];
        for ($current = $this; null !== $current->previous; $current = $current->previous) {
            $edits[] = $current->edit;
        }

        return array_reverse($edits);
    }

    public function set(string $column, mixed $value, ?RowCondition $when = null): self
    {
        $next = new self();
        $next->previous = $this;
        $next->edit = [$column, $value, $when];

        return $next;
    }

    public function apply(string $column, ColumnOperation|BuiltinOperation $operation, ?RowCondition $when = null): self
    {
        return $this->set($column, $operation, $when);
    }

    public function increment(string $column, int $delta, ?RowCondition $when = null): self
    {
        return $this->set($column, new Increment($delta), $when);
    }

    public function appendJsonValue(string $column, mixed $value, ?RowCondition $when = null): self
    {
        return $this->set($column, new AppendJsonValue($value), $when);
    }

    public function addJsonValueIfAbsent(string $column, mixed $value, ?RowCondition $when = null): self
    {
        return $this->set($column, new AddJsonValueIfAbsent($value), $when);
    }

    public function removeJsonValue(string $column, mixed $value, ?RowCondition $when = null): self
    {
        return $this->set($column, new RemoveJsonValue($value), $when);
    }

    public function mergeJsonObject(string $column, array|\stdClass $properties, ?RowCondition $when = null): self
    {
        return $this->set($column, new MergeJsonObject($properties), $when);
    }

    public function incrementJsonKey(string $column, string $key, int $delta, ?RowCondition $when = null): self
    {
        return $this->set($column, new IncrementJsonKey($key, $delta), $when);
    }
}
