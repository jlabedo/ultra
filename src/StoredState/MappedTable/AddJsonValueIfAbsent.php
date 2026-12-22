<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\JsonOperation;

final readonly class AddJsonValueIfAbsent extends JsonOperation
{
    public function __construct(
        public mixed $value,
    ) {}

    protected function edit(ColumnExpression $base): ColumnExpression
    {
        return $base->withListEdit('add', $this->value);
    }
}
