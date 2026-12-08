<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Routes source invalidations and configures projection replay. */
readonly class ProjectionRefresh
{
    private ProjectionSegments $segments;

    public function __construct(
        private CacheRefresh $cache,
        private TransactionManager $transactions,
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

    public function tracking(): RefreshTracking
    {
        return $this->cache->tracking();
    }

    private function workId(string $id): string
    {
        // Initial work IDs stay stable across changes to the family naming scheme.
        return json_encode([$this->initialWorkNamespace ?? $this->namespace, $id], JSON_THROW_ON_ERROR);
    }

    public function family(string $id): string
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

    /** Register a projection and schedule its initial replay. */
    public function activate(string $id): void
    {
        $this->catalog->definition($id);
        $this->transactions->transactional(function () use ($id): void {
            $this->ensureSegments([$id]);
        }, TransactionMode::JoinOrStart);
    }

    /** Newly created works already have a pending request and need no further invalidation.
     * @param list<string> $projectionIds
     * @return array<array-key,list<array{id:string,from:int,to:int}>>
     */
    private function ensureSegments(array $projectionIds): array
    {
        $families = array_map($this->family(...), $projectionIds);
        $segments = $this->segments->resolve($families);
        foreach ($projectionIds as $projectionId) {
            $family = $this->family($projectionId);
            if (isset($segments[$family])) {
                continue;
            }
            $created = $this->cache->activate($this->workId($projectionId), $family, ProjectionSegments::FULL_RANGE);
            if (!$created) {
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
        $this->catalog->definition($id);
        $this->transactions->transactional(function () use ($id, $change): void {
            $this->cache->lockRouting([$this->family($id)], true);
            $this->ensureSegments([$id]);
            $change();
        }, TransactionMode::JoinOrStart);
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist): void
    {
        /** @var array<array-key, array<int,true>> $buckets */
        $buckets = [];
        foreach ($this->catalog->enabledDefinitions() as $definition) {
            $id = $definition->projectionId;
            foreach ($events as $event) {
                if (!$definition->handles($event)) {
                    continue;
                }
                $bucket = $definition->bucketFor($event);
                if (null !== $bucket) {
                    $buckets[$id][$bucket] = true;
                }
            }
        }
        if ([] === $buckets) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $this->transactions->transactional(function () use ($persist, $buckets): void {
            $targets = $this->routeBuckets($buckets);
            $persist();
            $this->cache->invalidateInTransaction($targets);
        }, TransactionMode::JoinOrStart);
    }

    /**
     * @param array<array-key, array<int,true>> $buckets
     * @return list<array{work: string}>
     */
    private function routeBuckets(array $buckets): array
    {
        ksort($buckets, SORT_STRING);
        $targets = [];
        $keys = array_map(strval(...), array_keys($buckets));
        $segments = $this->ensureSegments($keys);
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
}
