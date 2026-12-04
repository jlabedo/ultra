<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\SignedRefreshWork;
use Ultra\CacheRefresh\SourceChange;
use Ultra\CacheRefresh\SynchronousCacheRefresh;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Full-range replay and live source payloads for a projection family. */
readonly class ProjectionRefresh implements SignedRefreshWork
{
    public function __construct(
        protected SynchronousCacheRefresh $cache,
        protected TransactionManager $transactions,
        private EventStore $events,
        protected ProjectionCatalog $catalog,
        protected string $family,
        private int $batchSize = 100,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Projection batch size must be positive.');
        }
    }

    private function workId(string $id): string
    {
        return json_encode([$this->family, $id], JSON_THROW_ON_ERROR);
    }

    public function phase(string $id): ?string
    {
        return $this->transactions->transactional(
            fn() => $this->cache->works($this->family, [$id])[0]['phase'] ?? null,
            TransactionMode::JoinOrStart,
        );
    }

    public function signature(string $key): ?string
    {
        $definition = $this->catalog->definition($key);
        return ProjectionMode::Synchronous === $definition->mode ? $definition->fingerprint : null;
    }

    /** Register history in building phase. */
    public function activate(string $id): void
    {
        $this->cache->activate($this->workId($id), $this->family, $id, $this->signature($id));
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist): void
    {
        $invalidPartition = false;
        $matches = [];
        $changes = [];
        foreach ($this->catalog->enabledDefinitions() as $definition) {
            $id = $definition->projectionId;
            foreach ($events as $event) {
                if (!$definition->handles($event)) {
                    continue;
                }
                if (!isset($event->domainIds[$definition->partitionDimension])) {
                    if (ProjectionMode::Asynchronous === $definition->mode) {
                        continue;
                    }
                    $invalidPartition = true;
                }
                $matches[$id][] = $event;
            }
            if (isset($matches[$id])) {
                $changes[$id] = ['id' => $this->workId($id), 'signature' => $this->signature($id), 'tags' => [null]];
            }
        }
        if ([] === $changes) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $this->transactions->transactional(function () use ($changes, $persist, $matches, $invalidPartition): void {
            if ($invalidPartition) {
                throw new \InvalidArgumentException('Managed projection events must carry their partition identifier.');
            }
            new SourceChange($this->cache)->apply($this->family, $changes, $persist, fn(string $id) => $this->catalog
                ->runtime($id)
                ->applyBatch($matches[$id]));
        }, TransactionMode::JoinOrStart);
    }

    public function rebuild(ProjectionRuntime $runtime, int $batchSize, bool $live): int
    {
        $id = $runtime->projectionId();
        if ($live && ProjectionMode::Synchronous !== $runtime->definition()->mode) {
            throw new \LogicException('Only synchronous projections can go live.');
        }
        $this->activate($id);
        $replay = new ProjectionReplay($this->events, $this->catalog, $batchSize);
        $work = $this->workId($id);
        $signature = $this->signature($id);
        if ($live) {
            $this->cache->goLive($work, $replay, $signature);
        } else {
            do {
                $more = $this->cache->refreshPage($work, $replay, $signature);
            } while ($more);
        }
        return $replay->processed;
    }

    public function refresh(string $key, ?string $cursor): RefreshProgress
    {
        return new ProjectionReplay($this->events, $this->catalog, $this->batchSize)->refresh($key, $cursor);
    }

    public function refreshTags(string $key, array $tags): void
    {
        throw new \LogicException('Projections accept whole-work invalidations only.');
    }
}
