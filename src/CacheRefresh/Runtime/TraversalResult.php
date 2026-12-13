<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class TraversalResult
{
    /** @param list<ScopeCursor> $updates */
    public function __construct(
        public ?string $cursor,
        public bool $more,
        public array $updates = [],
    ) {}
}
