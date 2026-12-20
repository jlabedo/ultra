<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\Postgres\Future;

/** The single projection integration point for direct and unit-of-work appends. */
final readonly class ProjectingEventStore implements EventStore
{
    public function __construct(
        private EventStore $inner,
        private ProjectionRefresh $refresh,
        private bool $buffered = false,
    ) {}

    /** @internal For EventStoreUnitOfWork when the application flush owns the queue. */
    public function buffered(): self
    {
        return new self($this->inner, $this->refresh, true);
    }

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        return $this->inner->load($query, $from, $to, $batchSize);
    }

    public function loadMany(array $reads, ?int $batchSize = null): Future
    {
        return $this->inner->loadMany($reads, $batchSize);
    }

    /** @param list<Event> $events */
    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        $this->refresh->append($events, fn() => $this->inner->append($events, ...$appendConditions), $this->buffered);
    }
}
