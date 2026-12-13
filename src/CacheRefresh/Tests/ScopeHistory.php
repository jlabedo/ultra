<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeCursor;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TargetedRefresh;

final class ScopeHistory implements TargetedRefresh
{
    /** @var array<array-key, list<array<array-key, ?string>>> */
    public array $seen = [];

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $cursors = [];
        foreach ($batch->scopes as $entry) {
            $cursors[$entry->scope] = $entry->cursor;
        }
        krsort($cursors, SORT_STRING);
        $this->seen[$batch->key][] = $cursors;
        return (
            1 === count($this->seen[$batch->key])
                ? new ScopeResult([new ScopeCursor('1', $batch->key . "\0"), new ScopeCursor('01', '')])
                : new ScopeResult([new ScopeCursor('01', null)])
        );
    }
}
