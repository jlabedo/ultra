<?php

declare(strict_types=1);

namespace Ultra\InMemory;

/**
 * @template T of array
 */
final class InMemoryArray
{
    /** @param T $values */
    public function __construct(
        public array $values,
    ) {}

    /** @return \Closure(): void */
    public function snapshot(): \Closure
    {
        $values = $this->values;

        return function () use ($values): void {
            $this->values = $values;
        };
    }
}
