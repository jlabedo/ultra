<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Ultra\Projection\ProjectionExecutionFilter;

/** @internal */
final class InMemoryProjectionExecutionFilter implements ProjectionExecutionFilter
{
    /** @var array<array-key, true> */
    private array $disabled = [];

    public function disable(string ...$projectionIds): void
    {
        foreach ($projectionIds as $projectionId) {
            $this->disabled[$projectionId] = true;
        }
    }

    public function isEnabled(string $projectionId): bool
    {
        return !isset($this->disabled[$projectionId]);
    }
}
