<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface SignedRefreshWork extends RefreshWork
{
    public function signature(string $key): ?string;
}
