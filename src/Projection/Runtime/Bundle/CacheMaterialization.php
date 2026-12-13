<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\UnitOfWork\TransactionalUnitOfWorkRunner;

/** @internal Reuse the projection buffer for each downstream calculation, after replay has released it. */
final readonly class CacheMaterialization
{
    /** @param list<string> $families */
    public function __construct(
        private array $families,
        private TransactionalUnitOfWorkRunner $runner,
    ) {}

    public function configure(CacheRefresh $cache): void
    {
        foreach ($this->families as $family) {
            $cache->pending()->materializeWith($family, $this->runner->runInTransaction(...));
        }
    }
}
