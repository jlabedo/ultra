<?php

declare(strict_types=1);

namespace Ultra\Projection;

/** @internal Determines which projections participate in automatic processing. */
interface ProjectionExecutionFilter
{
    public function isEnabled(string $projectionId): bool;
}
