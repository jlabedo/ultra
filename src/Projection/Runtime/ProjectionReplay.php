<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\EventStore\BucketHasher;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Sequence;

/** @internal */
final readonly class ProjectionReplay implements RefreshWork
{
    public function __construct(
        private CacheRefresh $cache,
        private EventStore $events,
        private ProjectionCatalog $catalog,
        private ProjectionDefinition $definition,
        private int $batchSize,
    ) {}

    public function refresh(string $key, ?string $cursor): RefreshProgress
    {
        $remaining = $this->batchSize;
        $parts = SegmentCursor::parts($cursor, ...ProjectionSegments::range($key));
        $visited = [];
        $entries = [];
        $more = false;
        while ([] !== $parts && $remaining > 0) {
            [$from, $to, $position] = array_shift($parts);
            $page = $this->events->load(
                $this->definition->streamQueryForSegment($from, $to),
                null === $position ? Checkpoint::beginning() : Checkpoint::deserialize($position),
                batchSize: $remaining,
            );
            foreach ($page->events as $index => $event) {
                $sequence = $page->sequences[$index] ?? throw new \LogicException(
                    'Projection traversal requires persisted event sequences.',
                );
                $entries[] = [$event, $sequence];
            }
            $remaining -= count($page->events);
            $visited[] = [$from, $to, $page->checkpoint->serialize()];
            $more = $more || $page->hasMore;
        }

        $positions = [...$parts, ...$visited];
        if ([] !== $entries) {
            $tags = array_values(array_unique(array_map(
                fn(array $entry): string => $entry[0]->domainIds[$this->definition->partitionDimension],
                $entries,
            )));
            $this->lockTags($tags);
            $local = $this->localCheckpoints($tags);
            $missing = [];
            foreach ($entries as [$event, $sequence]) {
                $id = $event->domainIds[$this->definition->partitionDimension];
                if (isset($local[$id]) && $local[$id]->contains(new Sequence($sequence))) {
                    continue;
                }
                $missing[] = $event;
            }
            if ([] !== $missing) {
                $this->catalog->runtime($this->definition->projectionId)->applyBatch($missing);
            }

            $covered = [];
            foreach ($local as $id => $checkpoint) {
                $global = SegmentCursor::checkpointFor($positions, BucketHasher::bucketFor((string) $id));
                if (!self::covers($global, $checkpoint)) {
                    continue;
                }
                $covered[$id] = null;
            }
            $this->cache->saveTagCursors($this->definition->projectionId, $covered);
        }

        return new RefreshProgress(SegmentCursor::encode($positions), $more || [] !== $parts);
    }

    public function refreshTags(string $key, array $tags, ?string $cursor): bool
    {
        $this->lockTags($tags);
        $this->catchUp($key, $tags, $cursor);
        return true;
    }

    /** @param list<string> $tags */
    private function lockTags(array $tags): void
    {
        $this->cache->lockTags(array_map(fn(string $tag): array => [
            'family' => $this->definition->projectionId,
            'tag' => $tag,
        ], $tags));
    }

    /** Called with the relevant tag locks already held.
     * @param list<string> $tags
     */
    public function catchUp(string $key, array $tags, ?string $cursor): void
    {
        $runtime = $this->catalog->runtime($this->definition->projectionId);
        $parts = SegmentCursor::parts($cursor, ...ProjectionSegments::range($key));
        $local = $this->localCheckpoints($tags);
        $cursors = [];
        foreach ($tags as $id) {
            $global = SegmentCursor::checkpointFor($parts, BucketHasher::bucketFor($id));
            $from = self::merge($global, $local[$id] ?? null);
            $query = $this->definition->streamQueryForPartition($id);
            do {
                $page = $this->events->load($query, $from);
                if ([] !== $page->events) {
                    $runtime->applyBatch($page->events);
                    $cursors[$id] = $page->checkpoint->serialize();
                }
                $from = $page->checkpoint;
            } while ($page->hasMore);
        }
        $this->cache->saveTagCursors($this->definition->projectionId, $cursors);
    }

    /**
     * @param list<string> $tags
     * @return array<array-key, Checkpoint>
     */
    private function localCheckpoints(array $tags): array
    {
        return array_map(
            Checkpoint::deserialize(...),
            $this->cache->tagCursors($this->definition->projectionId, $tags),
        );
    }

    private static function merge(Checkpoint $global, ?Checkpoint $local): Checkpoint
    {
        if (null === $local) {
            return $global;
        }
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
