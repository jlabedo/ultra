<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** A fixed identity shared by scope locks, cursor storage, producers and workers. */
final readonly class RefreshInstance
{
    public string $id;

    public function __construct(
        public string $family,
        public string $key = '[]',
        ?string $id = null,
    ) {
        $this->id = $id ?? json_encode([$family, $key], JSON_THROW_ON_ERROR);
    }
}
