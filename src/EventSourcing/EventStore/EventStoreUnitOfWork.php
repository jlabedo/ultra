<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * Buffers event-store appends while preserving read-your-own-pending-writes semantics through the EventStore API.
 *
 * The visible event list includes pending writes, while the checkpoint comes from the wrapped store so optimistic
 * concurrency stays aligned with the underlying transaction resource.
 */
final class EventStoreUnitOfWork implements EventStore, UnitOfWorkParticipant
{
    /** @var list<Event> */
    private array $bufferedEvents = [];

    /** @var list<AppendCondition> */
    private array $appendConditions = [];

    public function __construct(
        private readonly EventStore $inner,
    ) {}

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        $baseResult = $this->inner->load($query, $from, $to, $batchSize);
        return null === $to ? $this->withPending($baseResult) : $baseResult;
    }

    public function loadMany(array $reads, ?int $batchSize = null): array
    {
        return array_map($this->withPending(...), $this->inner->loadMany($reads, $batchSize));
    }

    private function withPending(LoadResult $baseResult): LoadResult
    {
        if ($baseResult->hasMore) {
            return $baseResult;
        }

        $query = $baseResult->baseQuery;
        $pending = $this->pendingEventsMatching($query);
        if ([] === $pending) {
            return $baseResult;
        }
        $pendingPositions = array_fill(0, count($pending), null);
        return new LoadResult(
            [...$baseResult->events, ...$pending],
            $baseResult->checkpoint,
            $query,
            sequences: null === $baseResult->sequences ? null : [...$baseResult->sequences, ...$pendingPositions],
            transactionIds: null === $baseResult->transactionIds
                ? null
                : [...$baseResult->transactionIds, ...$pendingPositions],
        );
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        if ([] === $events) {
            return;
        }

        array_push($this->bufferedEvents, ...$events);
        array_push($this->appendConditions, ...$appendConditions);
    }

    public function flush(): void
    {
        if ([] === $this->bufferedEvents) {
            return;
        }

        $this->inner->append($this->bufferedEvents, ...$this->appendConditions);
        $this->clear();
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->bufferedEvents;
    }

    public function clear(): void
    {
        $this->bufferedEvents = [];
        $this->appendConditions = [];
    }

    /**
     * @return list<Event>
     */
    private function pendingEventsMatching(StreamQuery $query): array
    {
        $pendingEvents = [];

        foreach ($this->bufferedEvents as $event) {
            if (!$query->matches($event)) {
                continue;
            }

            $pendingEvents[] = $event;
        }

        return $pendingEvents;
    }
}
