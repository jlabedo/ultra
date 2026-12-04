<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\EventStore\EventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;

final readonly class InMemoryProjectionRefresh extends ProjectionRefresh
{
    public function __construct(
        private InMemoryCacheRefresh $memory,
        TransactionManager $transactions,
        EventStore $events,
        ProjectionCatalog $catalog,
    ) {
        parent::__construct($memory, $transactions, $events, $catalog, 'projection');
    }

    public function processOne(): bool
    {
        return $this->memory->processOne([$this->family => $this], $this->catalog->isEnabled(...));
    }

    public function drain(): int
    {
        $count = 0;
        while ($this->processOne()) {
            ++$count;
        }
        return $count;
    }
}
