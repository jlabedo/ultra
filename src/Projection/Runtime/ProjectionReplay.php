<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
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
        ProjectionWork::assertKey($key);
        $page = $this->events->load(
            $this->definition->streamQuery(),
            ProjectionWork::checkpoint($cursor),
            batchSize: $this->batchSize,
        );
        if ([] !== $page->events) {
            $tags = array_values(array_unique(array_map(
                fn(Event $event): string => $event->domainIds[$this->definition->partitionDimension],
                $page->events,
            )));
            $this->lockTags($tags);
            $local = $this->localCheckpoints($tags);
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

            $covered = [];
            foreach ($local as $id => $checkpoint) {
                if (!self::covers($page->checkpoint, $checkpoint)) {
                    continue;
                }
                $covered[$id] = null;
            }
            $this->cache->saveTagCursors($this->definition->projectionId, $covered);
        }

        return new RefreshProgress($page->checkpoint->serialize(), $page->hasMore);
    }

    public function refreshTags(string $key, array $tags, ?string $cursor): bool
    {
        ProjectionWork::assertKey($key);
        $this->lockTags($tags);
        $this->catchUp($tags, $cursor);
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
    public function catchUp(array $tags, ?string $cursor): void
    {
        $runtime = $this->catalog->runtime($this->definition->projectionId);
        $global = ProjectionWork::checkpoint($cursor);
        $local = $this->localCheckpoints($tags);
        $cursors = [];
        foreach ($tags as $id) {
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
