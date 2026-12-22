<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedRowSetMetadata;

/** @internal Native operations have specialized plans. Applications implement ColumnOperation. */
interface BuiltinOperation
{
    public function bind(MappedRowSetMetadata $mapping, string $column, ColumnExpression $base): ColumnExpression;
}
