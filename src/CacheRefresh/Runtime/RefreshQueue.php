<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** Resolved scope requests for one source flush, direct append or worker batch. */
final class RefreshQueue
{
    /** @var array<array-key, array{executor: ?RefreshExecutor, scopes: non-empty-array<array-key, string>, locked: bool, traverse: bool}> */
    private array $pending = [];
    /** @var list<\Closure(): void> */
    private array $routes = [];
    private bool $draining = false;

    public function __construct(
        private readonly CacheRefresh $cache,
    ) {}

    /**
     * Use one executor per synchronous work. Omit it for durable worker requests.
     * Only append producers holding every scope lock until commit may pass locked.
     * @param non-empty-list<string> $scopes
     */
    public function enqueue(
        string $work,
        array $scopes,
        ?RefreshExecutor $synchronous = null,
        bool $locked = false,
        bool $scheduleTraversal = false,
    ): void {
        if (!isset($this->pending[$work])) {
            $this->pending[$work] = [
                'executor' => $synchronous,
                'scopes' => array_combine($scopes, $scopes),
                'locked' => $locked,
                'traverse' => $scheduleTraversal,
            ];
            return;
        }
        if ($this->pending[$work]['executor'] !== $synchronous) {
            throw new \LogicException('Conflicting refresh handlers for work ' . $work);
        }
        foreach ($scopes as $scope) {
            $this->pending[$work]['scopes'][$scope] = $scope;
        }
        $this->pending[$work]['locked'] = $locked && $this->pending[$work]['locked'];
        $this->pending[$work]['traverse'] = $scheduleTraversal || $this->pending[$work]['traverse'];
    }

    /** @param \Closure(): void $resolve Resolve targets against the producing batch's flushed rows. */
    public function afterWrites(\Closure $resolve): void
    {
        $this->routes[] = $resolve;
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->pending || [] !== $this->routes;
    }

    public function clear(): void
    {
        $this->pending = [];
        $this->routes = [];
    }

    /** Direct appends and workers must leave any surrounding application requests alone.
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function isolated(callable $operation): mixed
    {
        $outer = [$this->pending, $this->routes, $this->draining];
        $this->clear();
        $this->draining = false;
        try {
            $result = $operation();
            $this->flush();
            return $result;
        } finally {
            [$this->pending, $this->routes, $this->draining] = $outer;
        }
    }

    /** Drain successive waves within the caller's transaction. */
    public function flush(): void
    {
        if ($this->draining) {
            throw new \LogicException('Cannot recursively flush cache refreshes.');
        }
        $this->draining = true;
        try {
            for ($wave = 0; $this->hasPendingChanges(); ++$wave) {
                if ($wave >= 64) {
                    throw new \LogicException('Cache refresh exceeded 64 waves. Check for cyclic invalidations.');
                }
                $this->flushWave();
            }
        } finally {
            $this->clear();
            $this->draining = false;
        }
    }

    private function flushWave(): void
    {
        $routes = $this->routes;
        $this->routes = [];
        foreach ($routes as $resolve) {
            $resolve();
        }
        $requests = $this->pending;
        $this->pending = [];
        $locks = [];
        $targets = [];
        $traversals = [];
        foreach ($requests as $work => $request) {
            if ($request['traverse']) {
                $traversals[$work] = (string) $work;
            }
            if (null === $request['executor']) {
                foreach ($request['scopes'] as $scope) {
                    $targets[] = ['work' => (string) $work, 'tag' => $scope];
                }
            } elseif (!$request['locked']) {
                array_push($locks, ...$request['executor']->locks(array_values($request['scopes'])));
            }
        }
        $this->cache->invalidateInTransaction($targets);
        $this->cache->lockTags($locks);
        foreach ($requests as $work => $request) {
            $executor = $request['executor'];
            if (null === $executor) {
                continue;
            }
            $cursor = $this->cache->loadCursor((string) $work);
            if ($executor->refreshLockedScopes(array_values($request['scopes']), $cursor)) {
                $traversals[$work] = (string) $work;
            }
        }
        $this->cache->scheduleTraversals(array_values($traversals));
    }
}
