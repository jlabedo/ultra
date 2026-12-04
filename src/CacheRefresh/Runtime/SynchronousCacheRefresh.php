<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface SynchronousCacheRefresh extends CacheRefresh
{
    /** Fence historical and source transactions, drain pending work and commit the live phase. */
    public function goLive(string $id, RefreshWork $handler, ?string $signature = null): void;
}
