<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class ScopeCursor
{
    public function __construct(
        public string $scope,
        public ?string $cursor,
    ) {}
}
