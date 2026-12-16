<?php

declare(strict_types=1);

namespace Ultra\EventStore;

/**
 * Result of loading a stream query.
 */
readonly class LoadResult
{
    /**
     * @param list<Event> $events events matching the query, in replay order
     * @param ?list<?int> $sequences journal sequence per event, with null entries for pending events
     * @param ?list<?int> $transactionIds PostgreSQL transaction ID per event, with null entries for pending events
     */
    public function __construct(
        public array $events,
        public Checkpoint $checkpoint,
        public StreamQuery $baseQuery,
        public bool $hasMore = false,
        public ?array $sequences = null,
        public ?array $transactionIds = null,
    ) {}

    public function appendCondition(): AppendCondition
    {
        return new AppendCondition($this->checkpoint, $this->baseQuery);
    }
}
