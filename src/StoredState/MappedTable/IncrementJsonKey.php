<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\JsonOperation;

final readonly class IncrementJsonKey extends JsonOperation
{
    public function __construct(
        public string $key,
        public int $delta,
    ) {}

    protected function edit(ColumnExpression $base): ColumnExpression
    {
        return $base->withIncrementedKey($this->key, $this->delta);
    }
}
