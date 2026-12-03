<?php

declare(strict_types=1);

namespace Ultra\Projection\Coordination;

use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;

final readonly class ProjectionMaintenance implements ReadModelMaintenance
{
    public function __construct(
        private ProjectionCoordinator $coordinator,
        private int $batchSize = 100,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The projection batch size must be positive.');
        }
    }

    public function run(string $workerId, ?int $maxSteps = null): MaintenanceResult
    {
        $result = $this->coordinator->run($workerId, $this->batchSize, maxBatches: $maxSteps);
        if ($result->processedBatches > 0 || $result->requestedWorkerActivations > 0) {
            return MaintenanceResult::Progressed;
        }

        return $result->retryRecommended ? MaintenanceResult::Retry : MaintenanceResult::Idle;
    }
}
