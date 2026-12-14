<?php

declare(strict_types=1);

namespace Ultra\Mapper;

/** Distinguishes a collection key from a property with the same name in a runtime path. */
final readonly class CollectionKey
{
    public function __construct(
        public int|string $value,
    ) {}

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
