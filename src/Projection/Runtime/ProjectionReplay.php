<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;

/** @internal */
final class ProjectionReplay implements RefreshWork
{
    public int $processed = 0;

    public function __construct(
        private readonly EventStore $events,
        private readonly ProjectionCatalog $catalog,
        private readonly int $batchSize,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Batch size must be positive.');
        }
    }

    public function refresh(string $key, ?string $cursor): RefreshProgress
    {
        $runtime = $this->catalog->runtime($key);
        $page = $this->events->load(
            $runtime->definition()->streamQueryForSegment(0, 255),
            null === $cursor ? Checkpoint::beginning() : Checkpoint::deserialize($cursor),
            batchSize: $this->batchSize,
        );
        $runtime->applyBatch($page->events);
        $this->processed += count($page->events);
        return new RefreshProgress($page->checkpoint->serialize(), $page->hasMore);
    }

    public function refreshTags(string $key, array $tags): void
    {
        throw new \LogicException('Projections accept whole-work invalidations only.');
    }
}
