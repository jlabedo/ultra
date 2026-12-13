<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\FamilyWideScopes;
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

/** @internal */
final readonly class ProjectionReplay implements RefreshWork, FamilyWideScopes
{
    public function __construct(
        private EventStore $events,
        private ProjectionCatalog $catalog,
        private ProjectionDefinition $definition,
        private int $batchSize,
    ) {}

    public function traverse(TraversalContext $pass): TraversalResult
    {
        ProjectionWork::assertKey($pass->key);
        $covered = [];
        $page = $this->events->load(
            $this->definition->streamQuery(),
            ProjectionWork::checkpoint($pass->cursor),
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
        ProjectionWork::assertKey($batch->key);
        $runtime = $this->catalog->runtime($this->definition->projectionId);
        $global = ProjectionWork::checkpoint($batch->globalCursor);
        $cursors = [];
        foreach ($batch->scopes as $entry) {
            $id = $entry->scope;
            $local = null === $entry->cursor ? null : Checkpoint::deserialize($entry->cursor);
            $from = self::merge($global, $local);
            $updated = null;
            $query = $this->definition->streamQueryForPartition($id);
            do {
                $page = $this->events->load($query, $from);
                if ([] !== $page->events) {
                    $runtime->applyBatch($page->events);
                    $updated = $page->checkpoint;
                }
                $from = $page->checkpoint;
            } while ($page->hasMore);
            if (null !== $updated) {
                $cursors[] = new ScopeCursor($id, $updated->serialize());
            }
        }
        return new ScopeResult($cursors, scheduleTraversal: true);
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
