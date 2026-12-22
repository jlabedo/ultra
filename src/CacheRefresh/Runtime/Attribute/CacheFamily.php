<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class CacheFamily
{
    /**
     * @param list<class-string> $emits Typed invalidations this family can produce.
     * @param list<non-empty-string> $dependsOn Projection or cache family names whose initial traversals must finish first.
     */
    public function __construct(
        public string $name,
        public bool $synchronous = false,
        public array $emits = [],
        public bool $initialTraversal = false,
        public array $dependsOn = [],
    ) {}
}
