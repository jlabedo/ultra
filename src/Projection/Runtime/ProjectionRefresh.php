<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\EventStore\BucketHasher;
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
        private int $batchSize = 100,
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

    /** @param list<ProjectionDefinition> $definitions
     * @return array<array-key, ProjectionReplay>
     */
    protected function handlers(array $definitions): array
    {
        $handlers = [];
        foreach ($definitions as $definition) {
            $handlers[$definition->projectionId] = $this->replay($definition);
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

    /**
     * @param list<string> $projectionIds
     * @return array<array-key,list<array{id:string,from:int,to:int,new?:true}>>
     */
    private function ensureSegments(array $projectionIds, bool $schedule = true): array
    {
        $segments = $this->segments->resolve($projectionIds);
        foreach ($projectionIds as $family) {
            if (isset($segments[$family])) {
                continue;
            }
            $workId = json_encode(['projection', $family], JSON_THROW_ON_ERROR);
            $created = $this->cache->activate($workId, $family, ProjectionSegments::FULL_RANGE, $schedule);
            $segments[$family] = $created
                ? [['id' => $workId, 'from' => 0, 'to' => 255, 'new' => true]]
                : $this->segments->resolve([$family])[$family];
        }
        return $segments;
    }

    public function split(string $id, int $from, int $to): void
    {
        $this->changeSegments($id, fn() => $this->segments->split($id, $from, $to));
    }

    public function merge(string $id, int $from, int $to): void
    {
        $this->changeSegments($id, fn() => $this->segments->merge($id, $from, $to));
    }

    private function changeSegments(string $id, callable $change): void
    {
        $this->catalog->definition($id);
        $this->transactions->transactional(function () use ($id, $change): void {
            $this->cache->lockRouting([$id], true);
            $this->ensureSegments([$id]);
            $change();
        }, TransactionMode::JoinOrStart);
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist): void
    {
        /** @var array<array-key, array<array-key,int>> $partitions */
        $partitions = [];
        foreach ($this->catalog->enabledDefinitions() as $definition) {
            foreach ($events as $event) {
                if (!$definition->handles($event)) {
                    continue;
                }
                $tag = $event->domainIds[$definition->partitionDimension] ?? null;
                if (null !== $tag) {
                    $partitions[$definition->projectionId][$tag] = BucketHasher::bucketFor($tag);
                }
            }
        }
        if ([] === $partitions) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $this->transactions->transactional(
            function () use ($persist, $partitions): void {
                $routes = $this->routePartitions($partitions);
                $locks = [];
                foreach ($routes as $route) {
                    foreach ($route['tags'] as $tag) {
                        $locks[] = ['family' => $route['family'], 'tag' => $tag];
                    }
                }
                // Sequence assignment and refreshes of the same partition share this lock.
                $this->cache->lockTags($locks);
                $persist();
                $targets = [];
                $traversals = [];
                foreach ($routes as $route) {
                    $definition = $this->catalog->definition($route['family']);
                    $work = $route['work'];
                    if ($route['new'] || $definition->synchronous) {
                        $traversals[] = $work;
                    }
                    if ($definition->synchronous) {
                        $this->replay($definition)->catchUp(
                            $route['key'],
                            $route['tags'],
                            $this->cache->loadCursor($work),
                        );
                        continue;
                    }
                    foreach ($route['tags'] as $tag) {
                        $targets[] = ['work' => $work, 'tag' => $tag];
                    }
                }
                $this->cache->invalidateInTransaction($targets);
                $this->cache->scheduleTraversals($traversals);
            },
            TransactionMode::JoinOrStart,
        );
    }

    /**
     * @param array<array-key, array<array-key,int>> $partitions
     * @return list<array{work: string, family: string, key: string, tags: list<string>, new: bool}>
     */
    private function routePartitions(array $partitions): array
    {
        ksort($partitions, SORT_STRING);
        $routes = [];
        $keys = array_map(strval(...), array_keys($partitions));
        $segments = $this->ensureSegments($keys, schedule: false);
        foreach ($keys as $key) {
            foreach ($segments[$key] as $segment) {
                $tags = [];
                foreach ($partitions[$key] as $tag => $bucket) {
                    if ($bucket < $segment['from'] || $bucket > $segment['to']) {
                        continue;
                    }
                    $tags[] = (string) $tag;
                }
                if ([] !== $tags) {
                    $routes[] = [
                        'work' => $segment['id'],
                        'family' => $key,
                        'key' => $segment['from'] . '-' . $segment['to'],
                        'tags' => $tags,
                        'new' => $segment['new'] ?? false,
                    ];
                }
            }
        }
        return $routes;
    }

    private function replay(ProjectionDefinition $definition): ProjectionReplay
    {
        return new ProjectionReplay($this->cache, $this->events, $this->catalog, $definition, $this->batchSize);
    }
}
