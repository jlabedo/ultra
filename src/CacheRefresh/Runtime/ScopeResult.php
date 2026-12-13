<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class ScopeResult
{
    /** @param list<ScopeCursor> $updates Omit to keep progress, return a null cursor to remove it. */
    public function __construct(
        public array $updates = [],
        public bool $scheduleTraversal = false,
    ) {}
}
