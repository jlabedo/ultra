<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Ultra\Coordination\InMemory\InMemoryActivator;
use Ultra\Coordination\InMemory\InMemoryCoordinatorLease;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

/** The in-memory persistence shared by successive kernels in a single test process. */
final class InMemoryTestSession
{
    private static ?self $current = null;

    private ?InMemoryEventStore $eventStore = null;
    private ?InMemoryProjectionImplementation $projections = null;
    private ?InMemoryDirtyKeyTracker $dirtyKeys = null;
    private ?InMemoryCoordinatorLease $leases = null;
    private ?InMemoryActivator $activator = null;
    private ?InMemoryRefreshPublication $publication = null;
    private ?InMemoryTransactions $transactions = null;

    /** @var array<array-key, InMemoryQueue> */
    private array $queues = [];

    /** @var array<array-key, object> */
    private array $applicationState = [];

    private function __construct(
        private readonly ClockInterface $clock,
    ) {}

    public static function start(ClockInterface $clock = new SystemClock()): self
    {
        return self::$current = new self($clock);
    }

    public static function current(): self
    {
        return (
            self::$current ?? throw new \LogicException(
                'Start an Ultra in-memory test session before accessing its stores.',
            )
        );
    }

    public static function end(): void
    {
        self::$current = null;
    }

    /** Disable automatic execution for the rest of this test session. */
    public function disableProjections(string ...$projectionIds): void
    {
        $this->projectionFilter()->disable(...$projectionIds);
    }

    /** @internal */
    public function projectionFilter(): InMemoryProjectionExecutionFilter
    {
        return $this->getOrCreate(
            InMemoryProjectionExecutionFilter::class,
            static fn() => new InMemoryProjectionExecutionFilter(),
        );
    }

    /**
     * Reuse a backing object across kernel boots. Each ID must use the same state type throughout the test.
     *
     * @template T of object
     * @param callable(): T $factory
     * @return T
     */
    public function getOrCreate(string $id, callable $factory): object
    {
        if (isset($this->applicationState[$id])) {
            /** @var T $state */
            $state = $this->applicationState[$id];
        } else {
            $state = $factory();
            $this->applicationState[$id] = $state;
        }

        return $state;
    }

    public function eventStore(): InMemoryEventStore
    {
        if (null === $this->eventStore) {
            $store = new InMemoryEventStore();
            $this->transactions()->enlist($store->snapshot(...));
            $this->eventStore = $store;
        }

        return $this->eventStore;
    }

    public function queue(string $name = 'default'): InMemoryQueue
    {
        if (!isset($this->queues[$name])) {
            $queue = new InMemoryQueue($this->clock);
            $this->transactions()->enlist($queue->snapshot(...));
            $this->queues[$name] = $queue;
        }

        return $this->queues[$name];
    }

    public function projections(): InMemoryProjectionImplementation
    {
        if (null === $this->projections) {
            $transactions = $this->transactions();
            $projections = new InMemoryProjectionImplementation($this->clock);
            $transactions->enlist($projections->createStateRepository()->snapshot(...));
            $transactions->enlist($projections->createSegmentRepository()->snapshot(...));
            $transactions->enlist($projections->createDirtyKeyTracker()->snapshot(...));
            $transactions->enlist($projections->createCoordinatorLease()->snapshot(...));
            $this->projections = $projections;
        }

        return $this->projections;
    }

    public function dirtyKeys(): InMemoryDirtyKeyTracker
    {
        if (null === $this->dirtyKeys) {
            $tracker = new InMemoryDirtyKeyTracker();
            $this->transactions()->enlist($tracker->snapshot(...));
            $this->dirtyKeys = $tracker;
        }

        return $this->dirtyKeys;
    }

    public function leases(): InMemoryCoordinatorLease
    {
        if (null === $this->leases) {
            $leases = new InMemoryCoordinatorLease($this->clock);
            $this->transactions()->enlist($leases->snapshot(...));
            $this->leases = $leases;
        }

        return $this->leases;
    }

    public function activator(): InMemoryActivator
    {
        if (null === $this->activator) {
            $activator = new InMemoryActivator();
            $this->transactions()->enlist($activator->snapshot(...));
            $this->activator = $activator;
        }

        return $this->activator;
    }

    public function refreshPublication(): InMemoryRefreshPublication
    {
        if (null === $this->publication) {
            $publication = new InMemoryRefreshPublication();
            $this->transactions()->enlist($publication->snapshot(...));
            $this->publication = $publication;
        }

        return $this->publication;
    }

    public function rowDatabase(): InMemoryRowDatabase
    {
        return $this->getOrCreate(InMemoryRowDatabase::class, static fn() => new InMemoryRowDatabase());
    }

    public function transactions(): InMemoryTransactions
    {
        return $this->transactions ??= new InMemoryTransactions();
    }
}
