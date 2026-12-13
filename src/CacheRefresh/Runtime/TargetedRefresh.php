<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface TargetedRefresh
{
    /** Finish every requested scope in the current transaction. */
    public function refreshScopes(ScopeBatch $batch): ScopeResult;
}
