<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\AppendSequence;
use Ultra\MappedTable\Plan\BuiltinOperation;

/**
 * Ordered expressions within a single insert, upsert or update.
 * @phpstan-type Edit array{string, mixed, ?RowCondition}
 */
final class RowChanges
{
    /** @var AppendSequence<Edit>|null */
    private ?AppendSequence $blocks = null;

    /** @var list<Edit> Short descriptions only need this array. */
    private array $tail = [];

    /** @internal */
    public function isEmpty(): bool
    {
        return [] === $this->tail;
    }

    /**
     * @internal
     * @return list<Edit>
     */
    public function edits(): array
    {
        return null === $this->blocks ? $this->tail : [...$this->blocks->appendTo(), ...$this->tail];
    }

    public function set(string $column, mixed $value, ?RowCondition $when = null): self
    {
        $next = clone $this;
        if (AppendSequence::BLOCK_SIZE === count($this->tail)) {
            $block = AppendSequence::fromList($this->tail);
            $next->blocks = null === $this->blocks ? $block : AppendSequence::join($this->blocks, $block);
            $next->tail = [];
        }
        $next->tail[] = [$column, $value, $when];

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
