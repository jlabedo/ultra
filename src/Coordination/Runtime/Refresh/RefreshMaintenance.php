<?php

declare(strict_types=1);

namespace Ultra\Coordination\Refresh;

use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;

final readonly class RefreshMaintenance implements ReadModelMaintenance
{
    public function __construct(
        private RefreshWorker $worker,
        private RefreshHandler $handler,
    ) {}

    public function run(string $workerId, ?int $maxSteps = null): MaintenanceResult
    {
        $result = $this->worker->runPending(
            $this->handler->prepare(...),
            $maxSteps ?? RefreshWorker::DEFAULT_MAX_STEPS,
        );
        if ($result->publishedSteps > 0) {
            return MaintenanceResult::Progressed;
        }

        return RefreshStopReason::Idle === $result->stopReason ? MaintenanceResult::Idle : MaintenanceResult::Retry;
    }
}
