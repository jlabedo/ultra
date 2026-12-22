<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\JsonOperation;

final readonly class MergeJsonObject extends JsonOperation
{
    public function __construct(
        public array|\stdClass $properties,
    ) {}

    protected function edit(ColumnExpression $base): ColumnExpression
    {
        return $base->mergedWith($this->properties);
    }
}
