<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class RefreshWake
{
    public function __construct(
        public string $work,
        public int $id,
    ) {}
}
