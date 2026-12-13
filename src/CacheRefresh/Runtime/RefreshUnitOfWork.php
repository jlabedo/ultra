<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\UnitOfWork\UnitOfWork;

/** Optional adapter placed after the ordered group of source participants. */
final readonly class RefreshUnitOfWork implements UnitOfWork
{
    public function __construct(
        private CacheRefresh $cache,
    ) {}

    public function hasPendingChanges(): bool
    {
        return $this->cache->pending()->hasPendingChanges();
    }

    public function flush(): void
    {
        $this->cache->pending()->flush();
    }

    public function clear(): void
    {
        $this->cache->pending()->clear();
    }
}
