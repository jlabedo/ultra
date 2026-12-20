<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

/** @internal Collect root and collection checks until the caller accepts each input position. */
final class DeferredObservations
{
    /** @var array<int, list<\Closure(): void>> */
    private array $checks = [];

    /** @param \Closure(): void $check */
    public function add(int $position, \Closure $check): void
    {
        $this->checks[$position][] = $check;
    }

    public function accept(int $position): void
    {
        foreach ($this->checks[$position] ?? [] as $check) {
            $check();
        }
        unset($this->checks[$position]);
    }
}
