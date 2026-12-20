<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\EventStore\EventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;

final readonly class InMemoryProjectionRefresh extends ProjectionRefresh
{
    /** @param array<array-key, TargetedRefresh|Traversal> $families */
    public function __construct(
        private InMemoryCacheRefresh $memory,
        TransactionManager $transactions,
        EventStore $events,
        ProjectionCatalog $catalog,
        private array $families = [],
    ) {
        parent::__construct($memory, $transactions, $events, $catalog);
    }

    public function processOne(): bool
    {
        return $this->memory->processOne(
            $this->handlers($this->catalog->definitions(enabledOnly: true)) + $this->families,
        );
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
