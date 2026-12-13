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
use Ultra\EventStore\Event;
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
        if ([] !== $page->events) {
            $tags = array_values(array_unique(array_map(
                fn(Event $event): string => $event->domainIds[$this->definition->partitionDimension],
                $page->events,
            )));
            /** @var array<array-key, Checkpoint> $local */
            $local = [];
            foreach ($pass->lockScopes($tags) as $entry) {
                if (null === $entry->cursor) {
                    continue;
                }
                $local[$entry->scope] = Checkpoint::deserialize($entry->cursor);
            }
            $missing = [];
            foreach ($page->events as $index => $event) {
                $sequence = $page->sequences[$index] ?? throw new \LogicException(
                    'Projection traversal requires persisted event sequences.',
                );
                $id = $event->domainIds[$this->definition->partitionDimension];
                if (isset($local[$id]) && $local[$id]->contains(new Sequence($sequence))) {
                    continue;
                }
                $missing[] = $event;
            }
            if ([] !== $missing) {
                $this->catalog->runtime($this->definition->projectionId)->applyBatch($missing);
            }

            foreach ($local as $id => $checkpoint) {
                if (!self::covers($page->checkpoint, $checkpoint)) {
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
            $from = null === $entry->cursor ? $global : self::merge($global, Checkpoint::deserialize($entry->cursor));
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
                $runtime->applyBatch(array_values($events));
            }
        }
        return new ScopeResult(array_values($cursors), scheduleTraversal: true);
    }

    private static function merge(Checkpoint $global, Checkpoint $local): Checkpoint
    {
        return new Checkpoint(
            $global->gapFloor->isAtOrBefore($local->gapFloor) ? $local->gapFloor : $global->gapFloor,
            [...$global->gapSeqNos, ...$local->gapSeqNos],
        );
    }

    private static function covers(Checkpoint $global, Checkpoint $local): bool
    {
        if (!$local->gapFloor->isAtOrBefore($global->gapFloor)) {
            return false;
        }
        foreach ($local->gapSeqNos as $sequence) {
            if (!$global->contains($sequence)) {
                return false;
            }
        }
        return true;
    }
}
