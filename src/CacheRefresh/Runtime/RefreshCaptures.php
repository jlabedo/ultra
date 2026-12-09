<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal Shared by tracking instances that observe the same producer. */
final class RefreshCaptures
{
    /** @var array<string, non-empty-list<string>> */
    public array $active = [];

    /** @var array<string, true> */
    public array $recorded = [];
}
