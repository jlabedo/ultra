<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface RefreshWork
{
    /** Perform one bounded batch of the work-wide traversal. */
    public function refresh(string $key, ?string $cursor): RefreshProgress;

    /**
     * Bring the requested scopes up to date in this transaction.
     * @param non-empty-list<string> $tags
     * @return bool Whether to schedule a traversal after these tags are complete.
     */
    public function refreshTags(string $key, array $tags, ?string $cursor): bool;
}
