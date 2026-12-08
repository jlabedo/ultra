<?php

declare(strict_types=1);

namespace Ultra\Schema\Operations;

final readonly class DropFunction implements SchemaOperation
{
    /** @param list<string> $argumentTypes */
    public function __construct(
        public string $name,
        public array $argumentTypes,
    ) {}
}
