<?php

declare(strict_types=1);

namespace Ultra\StateStore\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class State
{
    /** @param string $tableId Stable Schema table ID. */
    public function __construct(
        public string $tableId,
    ) {}
}
