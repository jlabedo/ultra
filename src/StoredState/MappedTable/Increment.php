<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\BuiltinOperation;
use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\Schema\Codec\IntegerCodec;

final readonly class Increment implements BuiltinOperation
{
    public function __construct(
        public int $delta,
    ) {}

    /** @internal Keep separate additions when the net delta cannot be represented exactly. */
    public static function combine(int $previous, int $next): ?int
    {
        try {
            return IntegerCodec::add($previous, $next);
        } catch (\OverflowException) {
            return null;
        }
    }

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
