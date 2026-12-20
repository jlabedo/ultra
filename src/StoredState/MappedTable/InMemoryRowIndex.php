<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** @internal Multiple rows can share a key when a lookup omits the scope. */
final class InMemoryRowIndex
{
    /** @var array<string, int|array<int, true>> */
    private array $positions = [];

    /** @param list<string> $columns */
    public function __construct(
        private readonly array $columns,
    ) {}

    /**
     * @param array<string, int|string> $predicate
     * @return array<int, true>
     */
    public function matching(array $predicate): array
    {
        $positions = $this->positions[serialize(array_values($predicate))] ?? [];
        return is_int($positions) ? [$positions => true] : $positions;
    }

    /** @param array<string, mixed> $row */
    public function add(int $position, array $row): void
    {
        $key = $this->key($row);
        if (null === $key) {
            return;
        }

        // Only allocate a set when a second row shares the lookup key.
        if (!isset($this->positions[$key])) {
            $this->positions[$key] = $position;
        } elseif (is_int($this->positions[$key])) {
            $this->positions[$key] = [$this->positions[$key] => true, $position => true];
        } else {
            $this->positions[$key][$position] = true;
        }
    }

    /** @param array<string, mixed> $row */
    public function remove(int $position, array $row): void
    {
        $key = $this->key($row);
        if (null === $key) {
            return;
        }

        if (is_int($this->positions[$key])) {
            unset($this->positions[$key]);
            return;
        }

        unset($this->positions[$key][$position]);
        if ([] === $this->positions[$key]) {
            unset($this->positions[$key]);
        }
    }

    /** @param array<string, mixed> $row */
    private function key(array $row): ?string
    {
        $values = [];
        foreach ($this->columns as $column) {
            $value = $row[$column] ?? null;
            if (!is_int($value) && !is_string($value)) {
                return null;
            }
            $values[] = $value;
        }

        return serialize($values);
    }
}
