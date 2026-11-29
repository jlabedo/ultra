<?php

declare(strict_types=1);

namespace Ultra\InMemory;

/** A sequence shared by adapters using the same storage. */
final class InMemorySequence
{
    private int $value = 0;

    public function next(): int
    {
        return ++$this->value;
    }
}
