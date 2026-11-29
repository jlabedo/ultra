<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Projection\ProjectionSegmentRepositoryInterface;

interface ProjectionImplementationInterface
{
    public function createStateRepository(): \Ultra\Projection\ProjectionStateRepository;

    public function createSegmentRepository(): ProjectionSegmentRepositoryInterface;

    public function createDirtyKeyTracker(): DirtyKeyTracker;

    public function createCoordinatorLease(): CoordinatorLease;
}
