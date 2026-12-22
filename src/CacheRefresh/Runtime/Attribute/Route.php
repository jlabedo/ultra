<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Route
{
    /**
     * @param class-string $tag
     * @param list<string>|null $key Fixed instance targeted by every batch, if known before lookup.
     */
    public function __construct(
        public string $tag,
        public ?array $key = null,
    ) {}
}
