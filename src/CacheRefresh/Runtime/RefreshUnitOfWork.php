<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\UnitOfWork\UnitOfWorkParticipant;

/** Optional adapter placed after the ordered group of source participants. */
final readonly class RefreshUnitOfWork implements UnitOfWorkParticipant
{
    /** @param iterable<UnitOfWorkParticipant> $sources */
    public function __construct(
        private CacheRefresh $cache,
        private iterable $sources = [],
    ) {}

    public function hasPendingChanges(): bool
    {
        return !$this->cache->pending()->isDraining() && $this->cache->pending()->hasPendingChanges();
    }

    public function flush(): void
    {
        if (!$this->hasPendingChanges()) {
            return;
        }
        $this->cache->pending()->flush($this->flushWrites(...));
    }

    private function flushWrites(): void
    {
        foreach ($this->sources as $source) {
            if (!$source->hasPendingChanges()) {
                continue;
            }
            $source->flush();
        }
    }

    public function clear(): void
    {
        if (!$this->cache->pending()->isDraining()) {
            $this->cache->pending()->clear();
        }
    }
}
