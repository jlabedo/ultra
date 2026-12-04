<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class RefreshProgress
{
    public function __construct(
        public ?string $cursor,
        public bool $more,
    ) {}
}
