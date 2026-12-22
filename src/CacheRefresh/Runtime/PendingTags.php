<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal One batch per subscription. All routes resolve before the first calculation. */
final class PendingTags
{
    /** @var array<int, array{route: RefreshRoute, values: non-empty-list<string|object>}> */
    private array $inputs = [];

    public function add(RefreshRoute $route, string|object $value): void
    {
        $id = spl_object_id($route);
        if (isset($this->inputs[$id])) {
            $this->inputs[$id]['values'][] = $value;
            return;
        }
        $this->inputs[$id] = ['route' => $route, 'values' => [$value]];
    }

    public function resolve(CacheRefresh $cache): void
    {
        $fixed = [];
        foreach ($this->inputs as ['route' => $route]) {
            if (!$route->initialTraversal || null === $route->fixedInstance) {
                continue;
            }
            $fixed[$route->fixedInstance->id] = $route->fixedInstance;
        }
        $covered = [] === $fixed ? [] : $cache->coverByInitialTraversal(array_values($fixed));
        $targets = [];
        foreach ($this->inputs as ['route' => $route, 'values' => $values]) {
            if (null !== $route->fixedInstance && isset($covered[$route->fixedInstance->id])) {
                continue;
            }
            $cache->pending()->producing($route->family, static function () use ($route, $values, &$targets): void {
                foreach ($route->targets($values) as $target) {
                    if (null !== $route->fixedInstance && $route->fixedInstance->key !== $target->key) {
                        throw new \LogicException('Route returned a different instance than its declared key.');
                    }
                    $targets[$route->family][$target->key] ??= ['route' => $route, 'scopes' => [], 'traverse' => false];
                    if (null === $target->scope) {
                        $targets[$route->family][$target->key]['traverse'] = true;
                    } else {
                        $targets[$route->family][$target->key]['scopes'][$target->scope] = $target->scope;
                    }
                }
            });
        }
        ksort($targets, SORT_STRING);
        $registrations = [];
        $requests = [];
        $dynamic = [];
        foreach ($targets as $instances) {
            ksort($instances, SORT_STRING);
            foreach ($instances as $key => $request) {
                $route = $request['route'];
                $work = $route->fixedInstance ?? new RefreshInstance($route->family, $key);
                $requests[] = [$work, $request];
                if ($route->initialTraversal) {
                    if (!isset($fixed[$work->id])) {
                        $dynamic[] = $work;
                    }
                } else {
                    $registrations[] = $work;
                }
            }
        }
        if ([] !== $dynamic) {
            $covered += $cache->coverByInitialTraversal($dynamic);
        }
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
            $cache->pending()->enqueue($work->id, array_values($request['scopes']), $executor);
        }
        $cache->invalidateInTransaction($traversals);
    }
}
