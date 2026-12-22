<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\BuiltinOperation;
use Ultra\MappedTable\Plan\ColumnExpression;

final readonly class Increment implements BuiltinOperation
{
    public function __construct(
        public int $delta,
    ) {}

    /** @internal */
    public function bind(MappedRowSetMetadata $mapping, string $column, ColumnExpression $base): ColumnExpression
    {
        return $base->incrementedBy($this->deltaFor($mapping, $column));
    }

    /** @internal */
    public function deltaFor(MappedRowSetMetadata $mapping, string $column): int
    {
        if (!isset($mapping->incrementableColumnSet[$column])) {
            throw new \InvalidArgumentException(sprintf(
                'Increment requires a non-null mapped integer column outside the key, got "%s.%s".',
                $mapping->table,
                $column,
            ));
        }
        return $this->delta;
    }
}
