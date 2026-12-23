<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class Invalidations
{
    private RefreshQueue $queue;

    /**
     * @param array<class-string, list<RefreshRoute>> $routes
     * @param array<array-key, list<class-string>> $emits
     */
    public function __construct(
        CacheRefresh $cache,
        private array $routes,
        private array $emits = [],
    ) {
        $this->queue = $cache->pending();
    }

    public function invalidate(object $tag, object ...$others): void
    {
        $queue = $this->queue;
        $source = $queue->producer;
        foreach ([$tag, ...$others] as $input) {
            if (
                null !== $source
                && isset($this->emits[$source])
                && !in_array($input::class, $this->emits[$source], true)
            ) {
                throw new \LogicException($source . ' did not declare emission of ' . $input::class);
            }
            foreach ($this->routes[$input::class] ?? [] as $route) {
                $tags = $queue->tags();
                if (null !== $route->method) {
                    $tags->lookup($route, $input);
                    continue;
                }
                $key = '[]';
                $instance = $route->instanceBy;
                if (is_string($instance)) {
                    // @mago-expect analysis:ambiguous-object-property-access
                    // @mago-expect analysis:string-member-selector
                    $key = $tags->instanceKey((string) $input->{$instance});
                } elseif (null !== $instance) {
                    $key = IdentifierParts::encodeSelected(self::parts($input, $instance));
                }
                $scope = $route->scopeBy;
                if (is_string($scope)) {
                    // @mago-expect analysis:ambiguous-object-property-access
                    // @mago-expect analysis:string-member-selector
                    $scope = (string) $input->{$scope};
                } elseif (null !== $scope) {
                    $scope = self::parts($input, $scope);
                }
                $tags->add($route, $key, $scope);
            }
        }
    }

    /**
     * @param non-empty-list<string> $names
     * @return non-empty-list<string>
     */
    private static function parts(object $tag, array $names): array
    {
        $parts = [];
        foreach ($names as $name) {
            // @mago-expect analysis:ambiguous-object-property-access
            // @mago-expect analysis:string-member-selector
            $parts[] = (string) $tag->{$name};
        }
        return $parts;
    }
}
