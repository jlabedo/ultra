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
    private ?InMemoryRowDatabase $rowDatabase = null;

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
        return $this->eventStore ??= new InMemoryEventStore();
    }

    public function queue(string $name = 'default'): InMemoryQueue
    {
        return $this->queues[$name] ??= new InMemoryQueue($this->clock);
    }

    public function projections(): InMemoryProjectionImplementation
    {
        return $this->projections ??= new InMemoryProjectionImplementation($this->clock);
    }

    public function dirtyKeys(): InMemoryDirtyKeyTracker
    {
        return $this->dirtyKeys ??= new InMemoryDirtyKeyTracker();
    }

    public function leases(): InMemoryCoordinatorLease
    {
        return $this->leases ??= new InMemoryCoordinatorLease($this->clock);
    }

    public function activator(): InMemoryActivator
    {
        return $this->activator ??= new InMemoryActivator();
    }

    public function refreshPublication(): InMemoryRefreshPublication
    {
        return $this->publication ??= new InMemoryRefreshPublication();
    }

    public function rowDatabase(): InMemoryRowDatabase
    {
        return $this->rowDatabase ??= new InMemoryRowDatabase();
    }
}
