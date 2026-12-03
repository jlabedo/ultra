<?php

declare(strict_types=1);

namespace Ultra\Coordination\Maintenance;

interface ReadModelMaintenance
{
    /** Give the read model a turn with a positive step limit, or use its default when null. */
    public function run(string $workerId, ?int $maxSteps = null): MaintenanceResult;
}
