<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class RefreshOn
{
    /**
     * @param class-string $tag
     * @param non-empty-string|non-empty-list<non-empty-string>|null $instanceBy Null selects the global instance.
     * @param non-empty-string|non-empty-list<non-empty-string>|null $scopeBy Null schedules a traversal.
     */
    public function __construct(
        public string $tag,
        public string|array|null $instanceBy = null,
        public string|array|null $scopeBy = null,
    ) {}
}
