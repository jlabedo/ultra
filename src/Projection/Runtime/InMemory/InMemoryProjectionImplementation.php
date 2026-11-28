<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\Coordination\InMemory\InMemoryCoordinatorLease;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\NoOpProjectionTransactionManager;
use Ultra\Projection\ProjectionSegmentRepositoryInterface;
use Ultra\Projection\ProjectionTransactionManagerInterface;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

final class InMemoryProjectionImplementation implements ProjectionImplementationInterface
{
    private ?InMemoryProjectionStateRepository $states = null;
    private ?InMemoryProjectionSegmentRepository $segments = null;
    private ?DirtyKeyTracker $tracker = null;
    private ?CoordinatorLease $lease = null;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function createStateRepository(): InMemoryProjectionStateRepository
    {
        return $this->states ??= new InMemoryProjectionStateRepository();
    }

    public function createSegmentRepository(): ProjectionSegmentRepositoryInterface
    {
        return $this->segments ??= new InMemoryProjectionSegmentRepository($this->clock);
    }

    public function createDirtyKeyTracker(): DirtyKeyTracker
    {
        return $this->tracker ??= new InMemoryDirtyKeyTracker();
    }

    public function createCoordinatorLease(): CoordinatorLease
    {
        return $this->lease ??= new InMemoryCoordinatorLease($this->clock);
    }

    public function createTransactionManager(): ProjectionTransactionManagerInterface
    {
        return new NoOpProjectionTransactionManager();
    }
}
