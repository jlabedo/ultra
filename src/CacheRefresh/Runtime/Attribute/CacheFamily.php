<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class CacheFamily
{
    /** @param list<class-string> $emits Typed invalidations this family can produce. */
    public function __construct(
        public string $name,
        public bool $synchronous = false,
        public array $emits = [],
        public bool $initialTraversal = false,
    ) {}
}
