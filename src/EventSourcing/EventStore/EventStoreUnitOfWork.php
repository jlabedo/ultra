<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\Postgres\Future;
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

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        $page = $this->inner->load($query, $from, $to, $batchSize);
        if (null !== $to || [] === $this->bufferedEvents) {
            return $page;
        }
        $pending = $this->bufferedEvents;
        return $page->then(static fn(LoadResult $result): LoadResult => self::withPending($result, $pending));
    }

    public function loadMany(array $reads, ?int $batchSize = null): Future
    {
        $pages = $this->inner->loadMany($reads, $batchSize);
        $pending = $this->bufferedEvents;
        return [] === $pending
            ? $pages
            : $pages->then(static fn(array $results): array => array_map(
                static fn(LoadResult $result): LoadResult => self::withPending($result, $pending),
                $results,
            ));
    }

    /** @param list<Event> $events */
    private static function withPending(LoadResult $baseResult, array $events): LoadResult
    {
        if ($baseResult->hasMore) {
            return $baseResult;
        }

        $query = $baseResult->baseQuery;
        $pending = array_values(array_filter($events, $query->matches(...)));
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
        array_push($this->bufferedEvents, ...$events);
        array_push($this->appendConditions, ...$appendConditions);
    }

    public function flush(): void
    {
        if (!$this->hasPendingChanges()) {
            return;
        }

        $this->inner->append($this->bufferedEvents, ...$this->appendConditions);
        $this->clear();
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->bufferedEvents || [] !== $this->appendConditions;
    }

    public function clear(): void
    {
        $this->bufferedEvents = [];
        $this->appendConditions = [];
    }
}
