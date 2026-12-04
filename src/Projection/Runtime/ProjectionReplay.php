<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\OfflineRefreshWork;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\SignedRefreshWork;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;

/** @internal */
final class ProjectionReplay implements SignedRefreshWork, OfflineRefreshWork
{
    public int $processed = 0;

    public function __construct(
        private readonly EventStore $events,
        private readonly ProjectionCatalog $catalog,
        private readonly ProjectionDefinition $definition,
        private readonly int $batchSize,
        private readonly string $initialId,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Batch size must be positive.');
        }
    }

    public function initialWorks(): array
    {
        return [ProjectionSegments::FULL_RANGE => $this->initialId];
    }

    public function signature(string $key): ?string
    {
        return $this->definition->refreshSignature();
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
        $this->processed += count($events);
        return new RefreshProgress(SegmentCursor::encode([...$parts, ...$visited]), $more || [] !== $parts);
    }

    public function refreshTags(string $key, array $tags): void
    {
        throw new \LogicException('Projections accept whole-work invalidations only.');
    }
}
