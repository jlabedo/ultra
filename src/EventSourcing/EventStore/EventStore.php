<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\EventStore\Exception\ConcurrencyException;

/**
 * Stores events and exposes checkpointed reads plus optimistic concurrency over stream queries.
 */
interface EventStore
{
    public const int DEFAULT_BATCH_SIZE = 1000;

    /**
     * Load events matching the query.
     *
     * A null batchSize uses the store default. The limit bounds persisted events; a unit of work can add pending events to the final page.
     * Use LoadResult::hasMore to decide whether to continue from the returned checkpoint.
     */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        ?int $batchSize = null,
    ): LoadResult;

    /**
     * Load one catch-up page per input, preserving keys. An explicit batch size applies per read.
     * By default the store's page budget is divided between reads, with at least one event each.
     * @template K of array-key
     * @param array<K, StreamRead> $reads
     * @return array<K, LoadResult>
     */
    public function loadMany(array $reads, ?int $batchSize = null): array;

    /**
     * Append events to the store. An empty batch still checks any supplied conditions.
     *
     * If append conditions are provided, the store validates that no matching event has become visible after
     * each condition checkpoint. If not, a `ConcurrencyException` is thrown and nothing should be considered
     * committed by the caller.
     *
     * @param list<Event> $events
     *
     * @throws ConcurrencyException when any append condition is provided and its checkpoint has changed
     */
    public function append(array $events, AppendCondition ...$appendConditions): void;
}
