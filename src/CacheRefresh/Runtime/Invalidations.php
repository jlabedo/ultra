<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class Invalidations
{
    /**
     * @param array<class-string, list<RefreshRoute>> $routes
     * @param array<array-key, list<class-string>> $emits
     */
    public function __construct(
        private CacheRefresh $cache,
        private array $routes,
        private array $emits = [],
    ) {}

    public function invalidate(object $tag, object ...$others): void
    {
        $queue = $this->cache->pending();
        $source = $queue->producer();
        foreach ([$tag, ...$others] as $input) {
            if (
                null !== $source
                && isset($this->emits[$source])
                && !in_array($input::class, $this->emits[$source], true)
            ) {
                throw new \LogicException($source . ' did not declare emission of ' . $input::class);
            }
            foreach ($this->routes[$input::class] ?? [] as $route) {
                // The compiler verifies the public identifier on this exact tag class.
                // @mago-expect analysis:ambiguous-object-property-access
                // @mago-expect analysis:string-member-selector
                $value = null === $route->by ? $input : (string) $input->{$route->by};
                $queue->collect($route, $value);
            }
        }
    }
}
