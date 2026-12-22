<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** Read the named column at this point in a Batched write. */
final readonly class Column
{
    private function __construct(
        public string $name,
    ) {}

    public static function ref(string $name): self
    {
        return new self($name);
    }
}
