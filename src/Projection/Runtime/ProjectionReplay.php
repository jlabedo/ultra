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
use Ultra\EventStore\StreamQuery;

/** @internal */
final readonly class ProjectionReplay implements RefreshWork
{
    private const int READ_WINDOW = 32;
    private const int MAX_PARTITIONS = 32;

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
        $groups = [];
        foreach ($batch->scopes as $entry) {
            $from = null === $entry->cursor ? $global : self::merge($global, Checkpoint::deserialize($entry->cursor));
            // Bound the history we might reread for a partition ahead of its neighbours.
            $window = intdiv($from->gapFloor->value, self::READ_WINDOW);
            $groups[$window][$entry->scope] = $from;
        }
        $cursors = [];
        foreach ($groups as $group) {
            foreach (array_chunk($group, self::MAX_PARTITIONS, preserve_keys: true) as $partitions) {
                foreach ($this->replayPartitions($runtime, $partitions) as $id => $checkpoint) {
                    $cursors[] = new ScopeCursor((string) $id, $checkpoint->serialize());
                }
            }
        }
        return new ScopeResult($cursors, scheduleTraversal: true);
    }

    /**
     * @param array<array-key, Checkpoint> $partitions
     * @return array<array-key, Checkpoint>
     */
    private function replayPartitions(ProjectionRuntime $runtime, array $partitions): array
    {
        if ([] === $partitions) {
            return [];
        }
        $single = 1 === count($partitions) ? array_key_first($partitions) : null;
        $query = null !== $single
            ? $this->definition->streamQueryForPartition((string) $single)
            : StreamQuery::anyOf(...array_map(
                fn(int|string $id): StreamQuery => $this->definition->streamQueryForPartition((string) $id),
                array_keys($partitions),
            ));
        $from = self::sharedCheckpoint($partitions);
        $floors = [];
        $gaps = [];
        do {
            $page = $this->events->load($query, $from);
            $from = $page->checkpoint;
            if (
                null !== $single
                && [] !== $page->events
                && $from->isSimplePosition()
                && $from->gapFloor->value === ($page->sequences[count($page->events) - 1] ?? null)
            ) {
                // A stable single-partition page already ends at its last applied sequence.
                $runtime->applyBatch($page->events);
                $floors[$single] = $from->gapFloor;
                continue;
            }
            $missing = [];
            foreach ($page->events as $index => $event) {
                $id = $event->domainIds[$this->definition->partitionDimension];
                $sequence = new Sequence(
                    $page->sequences[$index] ?? throw new \LogicException(
                        'Projection replay requires persisted event sequences.',
                    ),
                );
                if ($sequence->isAtOrBefore($partitions[$id]->gapFloor)) {
                    continue;
                }
                $missing[] = $event;
                $floors[$id] ??= $partitions[$id]->gapFloor;
                if ($sequence->isAtOrBefore($from->gapFloor)) {
                    $floors[$id] = $sequence;
                } else {
                    $gaps[$id][] = $sequence;
                }
            }
            if ([] !== $missing) {
                $runtime->applyBatch($missing);
            }
        } while ($page->hasMore);

        $updated = [];
        foreach ($floors as $id => $last) {
            $updated[$id] = new Checkpoint($last, [...$partitions[$id]->gapSeqNos, ...($gaps[$id] ?? [])]);
        }
        return $updated;
    }

    /** @param non-empty-array<array-key, Checkpoint> $partitions */
    private static function sharedCheckpoint(array $partitions): Checkpoint
    {
        $first = reset($partitions);
        $floor = $first->gapFloor;
        $seen = [];
        foreach ($partitions as $checkpoint) {
            if ($checkpoint === $first) {
                continue;
            }
            if ($checkpoint->gapFloor->isAtOrBefore($floor)) {
                $floor = $checkpoint->gapFloor;
            }
            // Each event belongs to one partition. Local floors are applied sequences.
            // Exclude those exact points, leaving intervening sequences eligible.
            array_push($seen, $checkpoint->gapFloor, ...$checkpoint->gapSeqNos);
        }
        return [] === $seen ? $first : new Checkpoint($floor, [$first->gapFloor, ...$first->gapSeqNos, ...$seen]);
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
