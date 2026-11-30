<?php

declare(strict_types=1);

namespace Ultra\Mapper;

class DenormalizationContext
{
    public readonly Path $path;

    /** @param array<array-key, mixed> $values */
    public function __construct(
        ?Path $path = null,
        public readonly array $values = [],
    ) {
        $this->path = $path ?? Path::new();
    }

    public function with(?Path $path = null): self
    {
        return new self(path: $path ?? $this->path, values: $this->values);
    }
}
