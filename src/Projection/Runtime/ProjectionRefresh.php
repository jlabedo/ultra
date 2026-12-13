<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshExecutor;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Routes source invalidations and configures projection replay. */
readonly class ProjectionRefresh
{
    public function __construct(
        private CacheRefresh $cache,
        private TransactionManager $transactions,
        private EventStore $events,
        protected ProjectionCatalog $catalog,
        private int $batchSize = 100,
    ) {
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
            $this->ensureWorks([$id], schedule: true);
        }, TransactionMode::JoinOrStart);
    }

    /**
     * @param list<string> $families
     * @return array<array-key, ProjectionWork>
     */
    private function ensureWorks(array $families, bool $schedule): array
    {
        $works = [];
        foreach ($this->cache->registeredWorks($families) as $row) {
            $family = $row['family'];
            ProjectionWork::assertKey($row['work_key']);
            if (isset($works[$family])) {
                throw new \LogicException('Expected one work for projection ' . $family);
            }
            // A legacy merge can leave several checkpoints behind one full-range key.
            if (ProjectionWork::LEGACY_KEY === $row['work_key']) {
                ProjectionWork::checkpoint($this->cache->loadCursor($row['id']));
            }
            $works[$family] = new ProjectionWork($row['id'], false);
        }
        foreach ($families as $family) {
            if (isset($works[$family])) {
                continue;
            }
            $id = json_encode(['projection', $family], JSON_THROW_ON_ERROR);
            $works[$family] = new ProjectionWork($id, $this->cache->activate(
                $id,
                $family,
                ProjectionWork::KEY,
                $schedule,
            ));
        }
        return $works;
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist): void
    {
        /** @var array<array-key, non-empty-array<array-key, string>> $partitions */
        $partitions = [];
        foreach ($this->catalog->enabledDefinitions() as $definition) {
            foreach ($events as $event) {
                if (!$definition->handles($event)) {
                    continue;
                }
                $tag = $event->domainIds[$definition->partitionDimension] ?? null;
                if (null !== $tag) {
                    $partitions[$definition->projectionId][$tag] = $tag;
                }
            }
        }
        if ([] === $partitions) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $this->transactions->transactional(
            function () use ($persist, $partitions): void {
                ksort($partitions, SORT_STRING);
                $families = array_map(strval(...), array_keys($partitions));
                $works = $this->ensureWorks($families, schedule: false);
                $locks = [];
                $executors = [];
                foreach ($families as $family) {
                    $executor = new RefreshExecutor(
                        $this->cache,
                        $family,
                        ProjectionWork::KEY,
                        $this->replay($this->catalog->definition($family)),
                    );
                    $executors[$family] = $executor;
                    array_push($locks, ...$executor->locks(array_values($partitions[$family])));
                }
                // Sequence assignment and refreshes of the same partition share this lock.
                $this->cache->lockTags($locks);
                $persist();
                $targets = [];
                $traversals = [];
                foreach ($families as $family) {
                    $definition = $this->catalog->definition($family);
                    $work = $works[$family]->id;
                    $schedule = $works[$family]->created;
                    if ($definition->synchronous) {
                        $schedule =
                            $executors[$family]->refreshLockedScopes(
                                array_values($partitions[$family]),
                                $this->cache->loadCursor($work),
                            ) || $schedule;
                    }
                    if ($schedule) {
                        $traversals[] = $work;
                    }
                    if ($definition->synchronous) {
                        continue;
                    }
                    foreach ($partitions[$family] as $tag) {
                        $targets[] = ['work' => $work, 'tag' => $tag];
                    }
                }
                $this->cache->invalidateInTransaction($targets);
                $this->cache->scheduleTraversals($traversals);
            },
            TransactionMode::JoinOrStart,
        );
    }

    private function replay(ProjectionDefinition $definition): ProjectionReplay
    {
        return new ProjectionReplay($this->events, $this->catalog, $definition, $this->batchSize);
    }
}
