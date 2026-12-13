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
        if ([] === $targets) {
            return;
        }

        ksort($targets, SORT_STRING);
        $registrations = [];
        foreach ($targets as $instances) {
            foreach ($instances as $key => $request) {
                $family = $request['route']->family;
                $registrations[] = [
                    'id' => json_encode(['cache', $family, $key], JSON_THROW_ON_ERROR),
                    'family' => $family,
                    'work_key' => $key,
                ];
            }
        }
        $works = $cache->ensureWorks($registrations);
        $traversals = [];
        foreach ($targets as $instances) {
            ksort($instances, SORT_STRING);
            foreach ($instances as $key => $request) {
                $route = $request['route'];
                $family = $route->family;
                $handler = ($route->handler)();
                if ($request['traverse'] && !$handler instanceof Traversal) {
                    throw new \LogicException('Traversal unsupported for ' . $family);
                }
                $work = $works[$family][$key];
                if ($request['traverse']) {
                    $traversals[] = ['work' => $work];
                }
                if ([] !== $request['scopes']) {
                    if (!$handler instanceof TargetedRefresh) {
                        throw new \LogicException('Targeted refresh unsupported for ' . $family);
                    }
                    $executor = $route->synchronous ? new RefreshExecutor($cache, $family, $key, $handler) : null;
                    $cache->pending()->enqueue($work, array_values($request['scopes']), $executor);
                }
            }
        }
        $cache->invalidateInTransaction($traversals);
    }
}
