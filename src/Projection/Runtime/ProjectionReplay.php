<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeCursor;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Sequence;
use Ultra\EventStore\StreamRead;

/** @internal */
final readonly class ProjectionReplay implements RefreshWork
{
    public function __construct(
        private EventStore $events,
        private ProjectionCatalog $catalog,
        private ProjectionDefinition $definition,
        private int $batchSize,
    ) {}

    public function traverse(TraversalContext $pass): TraversalResult
    {
        $covered = [];
        $page = $this->events->load(
            $this->definition->streamQuery(),
            null === $pass->cursor ? Checkpoint::beginning() : Checkpoint::deserialize($pass->cursor),
            batchSize: $this->batchSize,
        );
        // Keep page offsets aligned with sequences and transaction IDs even for older, unroutable events.
        $partitions = [];
        foreach ($page->events as $index => $event) {
            $id = $event->domainIds[$this->definition->partitionDimension] ?? null;
            if (null !== $id) {
                $partitions[$index] = $id;
            }
        }
        if ([] !== $partitions) {
            $tags = array_values(array_unique($partitions));
            /** @var array<array-key, Checkpoint> $local */
            $local = [];
            foreach ($pass->lockScopes($tags) as $entry) {
                if (null === $entry->cursor) {
                    continue;
                }
                $local[$entry->scope] = Checkpoint::deserialize($entry->cursor);
            }
            $missing = [];
            foreach ($partitions as $index => $id) {
                $sequence = $page->sequences[$index] ?? throw new \LogicException(
                    'Projection traversal requires persisted event sequences.',
                );
                if (
                    isset($local[$id])
                    && $local[$id]->contains(new Sequence($sequence), $page->transactionIds[$index] ?? null)
                ) {
                    continue;
                }
                $missing[$sequence] = $page->events[$index];
            }
            if ([] !== $missing) {
                $this->catalog->runtime($this->definition->projectionId)->applyBatch($missing, keyedBySequence: true);
            }

            foreach ($local as $id => $checkpoint) {
                if (!$page->checkpoint->covers($checkpoint)) {
                    continue;
                }
                $covered[] = new ScopeCursor((string) $id, null);
            }
        }

        return new TraversalResult($page->checkpoint->serialize(), $page->hasMore, $covered);
    }

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $runtime = $this->catalog->runtime($this->definition->projectionId);
        $global = null === $batch->globalCursor
            ? Checkpoint::beginning()
            : Checkpoint::deserialize($batch->globalCursor);
        /** @var array<array-key, StreamRead> $reads */
        $reads = [];
        foreach ($batch->scopes as $entry) {
            $from = null === $entry->cursor ? $global : $global->merge(Checkpoint::deserialize($entry->cursor));
            $reads[$entry->scope] = new StreamRead($this->definition->streamQueryForPartition($entry->scope), $from);
        }
        $cursors = [];
        while ([] !== $reads) {
            $events = [];
            $pages = $this->events->loadMany($reads);
            $reads = [];
            foreach ($pages as $id => $page) {
                foreach ($page->events as $index => $event) {
                    $sequence = $page->sequences[$index] ?? throw new \LogicException(
                        'Projection replay requires persisted event sequences.',
                    );
                    $events[$sequence] = $event;
                }
                if ([] !== $page->events) {
                    $cursors[$id] = new ScopeCursor((string) $id, $page->checkpoint->serialize());
                }
                if ($page->hasMore) {
                    $reads[$id] = new StreamRead($page->baseQuery, $page->checkpoint);
                }
            }
            if ([] !== $events) {
                // Partition queries are disjoint. Preserve journal order within this flush.
                if (count($pages) > 1) {
                    ksort($events);
                }
                $runtime->applyBatch($events, keyedBySequence: true);
            }
        }
        return new ScopeResult(array_values($cursors), scheduleTraversal: true);
    }
}
