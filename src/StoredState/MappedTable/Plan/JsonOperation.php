<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\Schema\Codec\JsonbCodec;

/** @internal */
abstract readonly class JsonOperation implements BuiltinOperation
{
    /** @internal */
    final public function bind(MappedRowSetMetadata $mapping, string $column, ColumnExpression $base): ColumnExpression
    {
        $type = $mapping->column($column);
        if ('jsonb' !== $type->sqlType || !$type->codec instanceof JsonbCodec) {
            throw new \InvalidArgumentException(sprintf(
                'JSON updates require a jsonb column mapped with JsonbCodec, got "%s.%s".',
                $mapping->table,
                $column,
            ));
        }

        return $this->edit($base);
    }

    abstract protected function edit(ColumnExpression $base): ColumnExpression;
}
