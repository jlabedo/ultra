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
    /** @var array<array-key, \Closure(callable(): mixed): mixed> */
    private array $materializers = [];
    private ?PendingTags $tags = null;
    private ?string $producer = null;
    private bool $draining = false;
    /** @var (\Closure(): void)|null */
    private ?\Closure $flushWrites = null;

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
        if (null !== $synchronous && $synchronous->instance->id !== $work) {
            throw new \LogicException('The refresh executor belongs to a different work.');
        }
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

    /** @internal */
    public function collect(RefreshRoute $route, string|object $value): void
    {
        ($this->tags ??= new PendingTags())->add($route, $value);
    }

    /** @param \Closure(callable(): mixed): mixed $run Run one calculation and flush its buffers before returning. */
    public function materializeWith(string $family, \Closure $run): void
    {
        $this->materializers[$family] = $run;
    }

    /** @internal */
    public function producer(): ?string
    {
        return $this->producer;
    }

    /**
     * @internal
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function producing(string $family, callable $operation, bool $materialize = false): mixed
    {
        $outer = $this->producer;
        $this->producer = $family;
        try {
            /** @var T $result */
            $result = $materialize && isset($this->materializers[$family])
                ? $this->materializers[$family]($operation)
                : $operation();
            if ($materialize) {
                $this->flushWrites?->__invoke();
            }
        } finally {
            $this->producer = $outer;
        }
        return $result;
    }

    /** @param \Closure(): void $resolve Resolve targets against the producing batch's flushed rows. */
    public function afterWrites(\Closure $resolve): void
    {
        $family = $this->producer;
        $this->routes[] = null === $family
            ? $resolve
            : function () use ($family, $resolve): void {
                $this->producing($family, $resolve);
            };
    }

    public function hasPendingChanges(): bool
    {
        return null !== $this->tags || [] !== $this->pending || [] !== $this->routes;
    }

    public function clear(): void
    {
        $this->pending = [];
        $this->routes = [];
        $this->tags = null;
    }

    /** Direct appends and workers must leave any surrounding application requests alone.
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function isolated(callable $operation): mixed
    {
        $outer = [$this->pending, $this->routes, $this->draining, $this->tags, $this->flushWrites];
        $this->clear();
        $this->draining = false;
        $this->flushWrites = null;
        try {
            $result = $operation();
            $this->flush();
            return $result;
        } finally {
            [$this->pending, $this->routes, $this->draining, $this->tags, $this->flushWrites] = $outer;
        }
    }

    /** @internal A direct append can own the drain while a calculation flushes its buffers. */
    public function isDraining(): bool
    {
        return $this->draining;
    }

    /**
     * Drain successive waves within the caller's transaction.
     * @param (\Closure(): void)|null $flushWrites Persist buffered calculations before recording their progress.
     */
    public function flush(?\Closure $flushWrites = null): void
    {
        if ($this->draining) {
            throw new \LogicException('Cannot recursively flush cache refreshes.');
        }
        $this->draining = true;
        $this->flushWrites = $flushWrites;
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
            $this->flushWrites = null;
        }
    }

    private function flushWave(): void
    {
        $routes = $this->routes;
        $this->routes = [];
        foreach ($routes as $resolve) {
            $resolve();
        }
        $tags = $this->tags;
        $this->tags = null;
        $tags?->resolve($this->cache);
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
            if ($executor->refreshLockedScopes(array_values($request['scopes']))) {
                $traversals[$work] = (string) $work;
            }
        }
        $this->cache->scheduleTraversals(array_values($traversals));
    }
}
