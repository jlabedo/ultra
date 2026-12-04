<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\SourceChange;
use Ultra\CacheRefresh\SynchronousCacheRefresh;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Historical replay and live source payloads for a projection family. */
readonly class ProjectionRefresh
{
    private ProjectionSegments $segments;

    public function __construct(
        protected SynchronousCacheRefresh $cache,
        protected TransactionManager $transactions,
        private EventStore $events,
        protected ProjectionCatalog $catalog,
        private string $namespace,
        private int $batchSize = 100,
        private ?string $initialWorkNamespace = null,
    ) {
        $this->segments = new ProjectionSegments($cache);
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Projection batch size must be positive.');
        }
    }

    private function workId(string $id): string
    {
        // Initial work IDs stay stable across changes to the family naming scheme.
        return json_encode([$this->initialWorkNamespace ?? $this->namespace, $id], JSON_THROW_ON_ERROR);
    }

    private function family(string $id): string
    {
        return $this->namespace . ':' . $id;
    }

    /** @param list<ProjectionDefinition> $definitions
     * @return array<string, ProjectionReplay>
     */
    protected function handlers(array $definitions): array
    {
        $handlers = [];
        foreach ($definitions as $definition) {
            $handlers[$this->family($definition->projectionId)] = new ProjectionReplay(
                $this->events,
                $this->catalog,
                $definition,
                $this->batchSize,
            );
        }
        return $handlers;
    }

    public function phase(string $id): ?string
    {
        $family = $this->family($id);
        return $this->transactions->transactional(function () use ($family): ?string {
            $this->cache->lockRouting([$family]);
            return $this->cache->works($family)[0]['phase'] ?? null;
        }, TransactionMode::JoinOrStart);
    }

    /** Register history in building phase. */
    public function activate(string $id): void
    {
        $signature = $this->catalog->definition($id)->refreshSignature();
        if (null !== $signature) {
            $this->cache->activate($this->workId($id), $this->family($id), ProjectionSegments::FULL_RANGE, $signature);
            return;
        }
        $this->transactions->transactional(function () use ($id): void {
            $this->cache->lockRouting([$this->family($id)]);
            $this->ensureSegments([$id]);
        }, TransactionMode::JoinOrStart);
    }

    /** @param list<string> $projectionIds
     * @return array<array-key,list<array{id:string,from:int,to:int}>>
     */
    private function ensureSegments(array $projectionIds, bool $skipNew = false): array
    {
        $families = array_map($this->family(...), $projectionIds);
        $segments = $this->segments->resolve($families);
        foreach ($projectionIds as $projectionId) {
            $family = $this->family($projectionId);
            if (isset($segments[$family])) {
                continue;
            }
            $created = $this->cache->activate($this->workId($projectionId), $family, ProjectionSegments::FULL_RANGE);
            if (!$created || !$skipNew) {
                $segments[$family] = $this->segments->resolve([$family])[$family];
            }
        }
        return $segments;
    }

    public function split(string $id, int $from, int $to): void
    {
        $this->changeSegments($id, fn() => $this->segments->split($this->family($id), $from, $to));
    }

    public function merge(string $id, int $from, int $to): void
    {
        $this->changeSegments($id, fn() => $this->segments->merge($this->family($id), $from, $to));
    }

    private function changeSegments(string $id, callable $change): void
    {
        if (ProjectionMode::Asynchronous !== $this->catalog->definition($id)->mode) {
            throw new \LogicException('Only asynchronous projections can be partitioned.');
        }
        $this->transactions->transactional(function () use ($id, $change): void {
            $this->cache->lockRouting([$this->family($id)], true);
            $this->ensureSegments([$id]);
            $change();
        }, TransactionMode::JoinOrStart);
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist): void
    {
        $invalidPartition = false;
        $matches = [];
        $changes = [];
        /** @var array<array-key, array<int,true>> $buckets */
        $buckets = [];
        foreach ($this->catalog->enabledDefinitions() as $definition) {
            $id = $definition->projectionId;
            foreach ($events as $event) {
                if (!$definition->handles($event)) {
                    continue;
                }
                if (ProjectionMode::Asynchronous === $definition->mode) {
                    $bucket = $definition->bucketFor($event);
                    if (null !== $bucket) {
                        $buckets[$id][$bucket] = true;
                    }
                } else {
                    $invalidPartition = $invalidPartition || !isset($event->domainIds[$definition->partitionDimension]);
                    $matches[$id][] = $event;
                }
            }
            if (isset($matches[$id])) {
                $changes[$id] = [
                    'family' => $this->family($id),
                    'key' => ProjectionSegments::FULL_RANGE,
                    'id' => $this->workId($id),
                    'signature' => $definition->refreshSignature(),
                    'tags' => [null],
                ];
            }
        }
        if ([] === $changes && [] === $buckets) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $this->transactions->transactional(function () use (
            $changes,
            $persist,
            $matches,
            $invalidPartition,
            $buckets,
        ): void {
            if ($invalidPartition) {
                throw new \InvalidArgumentException('Managed projection events must carry their partition identifier.');
            }
            $targets = $this->routeBuckets($buckets);
            new SourceChange($this->cache)->applyGrouped($changes, $persist, function (string $id) use (
                $matches,
            ): void {
                $this->catalog->runtime($id)->applyBatch($matches[$id]);
            });
            $this->cache->invalidateInTransaction($targets);
        }, TransactionMode::JoinOrStart);
    }

    /**
     * @param array<array-key, array<int,true>> $buckets
     * @return list<array{work: string}>
     */
    private function routeBuckets(array $buckets): array
    {
        if ([] === $buckets) {
            return [];
        }
        ksort($buckets, SORT_STRING);
        $targets = [];
        $keys = array_map(strval(...), array_keys($buckets));
        $this->cache->lockRouting(array_map($this->family(...), $keys));
        $segments = $this->ensureSegments($keys, skipNew: true);
        foreach ($keys as $key) {
            foreach ($segments[$this->family($key)] ?? [] as $segment) {
                foreach ($buckets[$key] as $bucket => $_) {
                    if ($bucket < $segment['from'] || $bucket > $segment['to']) {
                        continue;
                    }

                    $targets[] = ['work' => $segment['id']];
                    break;
                }
            }
        }
        return $targets;
    }

    public function rebuild(ProjectionRuntime $runtime, int $batchSize, bool $live): int
    {
        $id = $runtime->projectionId();
        if ($live && ProjectionMode::Synchronous !== $runtime->definition()->mode) {
            throw new \LogicException('Only synchronous projections can go live.');
        }
        $this->activate($id);
        $replay = new ProjectionReplay($this->events, $this->catalog, $runtime->definition(), $batchSize);
        $work = $this->workId($id);
        $signature = $runtime->definition()->refreshSignature();
        if ($live) {
            $this->cache->goLive($work, $replay, $signature);
        } elseif (null === $signature) {
            do {
                $more = $this->transactions->transactional(function () use ($id, $replay): bool {
                    $family = $this->family($id);
                    $this->cache->lockRouting([$family]);
                    $pending = false;
                    foreach ($this->segments->resolve([$family])[$family] as $segment) {
                        $pending = $this->cache->refreshPage($segment['id'], $replay) || $pending;
                    }
                    return $pending;
                }, TransactionMode::JoinOrStart);
            } while ($more);
        } else {
            do {
                $more = $this->cache->refreshPage($work, $replay, $signature);
            } while ($more);
        }
        return $replay->processed;
    }
}
