<?php

declare(strict_types=1);

namespace Ultra\StateStore\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class State
{
    /** @param string $table Stable Schema table ID shared with MapTable. */
    public function __construct(
        public string $table,
    ) {}
}
