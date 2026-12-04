<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface RefreshWork
{
    /** Perform one bounded batch of the work-wide traversal. */
    public function refresh(string $key, ?string $cursor): RefreshProgress;

    /** @param non-empty-list<string> $tags Recalculate these scopes completely in this transaction. */
    public function refreshTags(string $key, array $tags): void;
}
