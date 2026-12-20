<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshExecutor;
use Ultra\CacheRefresh\RefreshInstance;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Routes source invalidations and configures projection replay. */
readonly class ProjectionRefresh
{
    public const int DEFAULT_TRAVERSAL_BATCH_SIZE = 1024;

    public function __construct(
        private CacheRefresh $cache,
        private TransactionManager $transactions,
        private EventStore $events,
        protected ProjectionCatalog $catalog,
        private int $batchSize = self::DEFAULT_TRAVERSAL_BATCH_SIZE,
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
        $instance = new RefreshInstance($id);
        $this->transactions->transactional(fn() => $this->cache->activate(
            $instance->id,
            $instance->family,
            $instance->key,
        ), TransactionMode::JoinOrStart);
    }

    /** @param list<Event> $events */
    public function append(array $events, callable $persist, bool $buffered = false): void
    {
        /** @var array<array-key, non-empty-array<array-key, string>> $partitions */
        $partitions = [];
        foreach ($events as $event) {
            foreach ($this->catalog->routesFor($event->eventType) as $id => $dimension) {
                $tag = $event->domainIds[$dimension] ?? null;
                if (null !== $tag) {
                    $partitions[$id][$tag] = $tag;
                }
            }
        }
        foreach ($partitions as $id => $_) {
            if ($this->catalog->isEnabled((string) $id)) {
                continue;
            }
            unset($partitions[$id]);
        }
        if ([] === $partitions) {
            $this->transactions->transactional($persist, TransactionMode::JoinIfActive);
            return;
        }
        $queue = $this->cache->pending();
        $append = function () use ($persist, $partitions, $queue): void {
            ksort($partitions, SORT_STRING);
            $families = array_map(strval(...), array_keys($partitions));
            $works = array_map(static fn(string $family): RefreshInstance => new RefreshInstance($family), $families);
            $locks = [];
            $executors = [];
            foreach ($works as $work) {
                $family = $work->family;
                $executor = new RefreshExecutor(
                    $this->cache,
                    $work,
                    $this->replay($this->catalog->definition($family)),
                );
                $executors[$family] = $executor;
                array_push($locks, ...$executor->locks(array_values($partitions[$family])));
            }
            // Sequence assignment and refreshes of the same partition share this lock.
            $created = $this->cache->ensureWorks($works, $locks);
            $persist();
            foreach ($works as $work) {
                $family = $work->family;
                $queue->enqueue(
                    $work->id,
                    array_values($partitions[$family]),
                    $this->catalog->definition($family)->synchronous ? $executors[$family] : null,
                    locked: true,
                    scheduleTraversal: isset($created[$work->id]),
                );
            }
        };
        if ($buffered) {
            $append();
            return;
        }
        $this->transactions->transactional(static fn() => $queue->isolated($append), TransactionMode::JoinOrStart);
    }

    private function replay(ProjectionDefinition $definition): ProjectionReplay
    {
        return new ProjectionReplay($this->events, $this->catalog, $definition, $this->batchSize);
    }
}
