<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal One batch per subscription. All routes resolve before the first calculation. */
final class PendingTags
{
    /** @var array<int, array{route: RefreshRoute, values: non-empty-list<object>}> */
    private array $inputs = [];

    /**
     * @var array<array-key, array<string, array{
     *     route: RefreshRoute,
     *     scopes: list<string|non-empty-list<string>>,
     *     traverse: bool
     * }>>
     */
    private array $targets = [];

    /** @var array<array-key, string> */
    private array $instanceKeys = [];

    /** Reuse the canonical key across all selectors in this wave, without retaining tags. */
    public function instanceKey(string $id): string
    {
        return $this->instanceKeys[$id] ??= IdentifierParts::encodeSelected([$id]);
    }

    public function lookup(RefreshRoute $route, object $tag): void
    {
        $id = spl_object_id($route);
        if (isset($this->inputs[$id])) {
            $this->inputs[$id]['values'][] = $tag;
            return;
        }
        $this->inputs[$id] = ['route' => $route, 'values' => [$tag]];
    }

    /** @param string|non-empty-list<string>|null $scope */
    public function add(RefreshRoute $route, string $key, string|array|null $scope): void
    {
        $family = $route->family;
        if (!isset($this->targets[$family][$key])) {
            $this->targets[$family][$key] = ['route' => $route, 'scopes' => [], 'traverse' => false];
        }
        if (null === $scope) {
            $this->targets[$family][$key]['traverse'] = true;
        } else {
            $this->targets[$family][$key]['scopes'][] = $scope;
        }
    }

    public function resolve(CacheRefresh $cache): void
    {
        foreach ($this->inputs as ['route' => $route, 'values' => $values]) {
            $cache->pending()->producing($route->family, function () use ($route, $values): void {
                foreach ($route->targets($values) as $target) {
                    $this->add($route, $target->key, $target->scope);
                }
            });
        }
        $targets = $this->targets;
        ksort($targets, SORT_STRING);
        $registrations = [];
        $requests = [];
        $initial = [];
        foreach ($targets as $instances) {
            ksort($instances, SORT_STRING);
            foreach ($instances as $key => $request) {
                $route = $request['route'];
                $work = new RefreshInstance($route->family, $key);
                $requests[] = [$work, $request];
                if ($route->initialTraversal) {
                    $initial[] = $work;
                } else {
                    $registrations[] = $work;
                }
            }
        }
        $covered = [] === $initial ? [] : $cache->coverByInitialTraversal($initial);
        if ([] !== $registrations) {
            $cache->ensureWorks($registrations);
        }
        $traversals = [];
        foreach ($requests as [$work, $request]) {
            $route = $request['route'];
            if (isset($covered[$work->id])) {
                continue;
            }
            $handler = ($route->handler)();
            if ($request['traverse']) {
                if (!$handler instanceof Traversal) {
                    throw new \LogicException('Traversal unsupported for ' . $work->family);
                }
                $traversals[] = ['work' => $work->id];
            }
            if ([] === $request['scopes']) {
                continue;
            }
            if (!$handler instanceof TargetedRefresh) {
                throw new \LogicException('Targeted refresh unsupported for ' . $work->family);
            }
            $executor = $route->synchronous ? new RefreshExecutor($cache, $work, $handler) : null;
            $cache->pending()->enqueue(
                $work->id,
                array_map(IdentifierParts::encodeSelected(...), $request['scopes']),
                $executor,
            );
        }
        $cache->invalidateInTransaction($traversals);
    }
}
