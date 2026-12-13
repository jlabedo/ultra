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
        $targets = [];
        foreach ($this->inputs as ['route' => $route, 'values' => $values]) {
            $cache->pending()->producing($route->family, static function () use ($route, $values, &$targets): void {
                foreach ($route->targets($values) as $target) {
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
        $traversals = [];
        foreach ($targets as $instances) {
            ksort($instances, SORT_STRING);
            foreach ($instances as $key => $request) {
                $route = $request['route'];
                $handler = ($route->handler)();
                $work = new RefreshInstance($route->family, $key);
                $registrations[] = $work;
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
        }
        if ([] === $registrations) {
            return;
        }
        $cache->ensureWorks($registrations);
        $cache->invalidateInTransaction($traversals);
    }
}
