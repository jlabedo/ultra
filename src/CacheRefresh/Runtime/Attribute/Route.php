<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Route
{
    /** @param class-string $tag */
    public function __construct(
        public string $tag,
    ) {}
}
