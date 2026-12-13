<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\UnitOfWork\UnitOfWork;

/** @internal Standalone calculations use the same participants as the application. */
final readonly class CacheMaterialization
{
    /** @param list<string> $families */
    public function __construct(
        private array $families,
        private UnitOfWork $runner,
    ) {}

    public function configure(CacheRefresh $cache): void
    {
        foreach ($this->families as $family) {
            $cache->pending()->materializeWith($family, fn(callable $work) => $this->runner->isActive()
                ? $work()
                : $this->runner->runInTransaction($work));
        }
    }
}
