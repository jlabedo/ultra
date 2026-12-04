<?php

declare(strict_types=1);

namespace Ultra\Coordination\Maintenance;

/** One queue delivery is one maintenance step. */
final readonly class QueueMaintenance implements ReadModelMaintenance
{
    /** @param \Closure(): bool $processOne */
    public function __construct(
        private \Closure $processOne,
    ) {}

    public function run(string $workerId, ?int $maxSteps = null): MaintenanceResult
    {
        $budget = $maxSteps ?? 32;
        if ($budget < 1) {
            throw new \InvalidArgumentException('The projection batch limit must be positive.');
        }
        $count = 0;
        while ($count < $budget && ($this->processOne)()) {
            ++$count;
        }
        return 0 === $count ? MaintenanceResult::Idle : MaintenanceResult::Progressed;
    }
}
