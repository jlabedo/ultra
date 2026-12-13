<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class RefreshOn
{
    /** @param class-string $tag */
    public function __construct(
        public string $tag,
        public string $by,
    ) {}
}
