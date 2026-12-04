<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface OfflineRefreshWork extends RefreshWork
{
    /** Initial work IDs indexed by work key, used when deploying an empty family.
     * @return non-empty-array<array-key, string>
     */
    public function initialWorks(): array;
}
