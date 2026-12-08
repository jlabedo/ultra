<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;

/** @internal */
final readonly class ProjectionReplay implements RefreshWork
{
    public function __construct(
        private EventStore $events,
        private ProjectionCatalog $catalog,
        private ProjectionDefinition $definition,
        private int $batchSize,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Batch size must be positive.');
        }
    }

    public function refresh(string $key, ?string $cursor): RefreshProgress
    {
        $runtime = $this->catalog->runtime($this->definition->projectionId);
        $remaining = $this->batchSize;
        $parts = SegmentCursor::parts($cursor, ...ProjectionSegments::range($key));
        $visited = [];
        $events = [];
        $more = false;
        while ([] !== $parts && $remaining > 0) {
            [$from, $to, $position] = array_shift($parts);
            $page = $this->events->load(
                $runtime->definition()->streamQueryForSegment($from, $to),
                null === $position ? Checkpoint::beginning() : Checkpoint::deserialize($position),
                batchSize: $remaining,
            );
            array_push($events, ...$page->events);
            $remaining -= count($page->events);
            $visited[] = [$from, $to, $page->checkpoint->serialize()];
            $more = $more || $page->hasMore;
        }
        $runtime->applyBatch($events);
        return new RefreshProgress(SegmentCursor::encode([...$parts, ...$visited]), $more || [] !== $parts);
    }

    public function refreshTags(string $key, array $tags): void
    {
        throw new \LogicException('Projections accept whole-work invalidations only.');
    }
}
