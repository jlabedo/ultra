<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\Coordination\InMemory\InMemoryCoordinatorLease;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

final class InMemoryProjectionImplementation implements ProjectionImplementationInterface
{
    private ?InMemoryProjectionStateRepository $states = null;
    private ?InMemoryProjectionSegmentRepository $segments = null;
    private ?InMemoryDirtyKeyTracker $tracker = null;
    private ?InMemoryCoordinatorLease $lease = null;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function createStateRepository(): InMemoryProjectionStateRepository
    {
        return $this->states ??= new InMemoryProjectionStateRepository();
    }

    public function createSegmentRepository(): InMemoryProjectionSegmentRepository
    {
        return $this->segments ??= new InMemoryProjectionSegmentRepository($this->clock);
    }

    public function createDirtyKeyTracker(): InMemoryDirtyKeyTracker
    {
        return $this->tracker ??= new InMemoryDirtyKeyTracker();
    }

    public function createCoordinatorLease(): InMemoryCoordinatorLease
    {
        return $this->lease ??= new InMemoryCoordinatorLease($this->clock);
    }
}
