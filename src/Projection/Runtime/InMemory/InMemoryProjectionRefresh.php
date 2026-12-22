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
    /**
     * @param array<array-key, TargetedRefresh|Traversal> $families
     * @param array<array-key, list<string>> $dependencies
     */
    public function __construct(
        private InMemoryCacheRefresh $memory,
        TransactionManager $transactions,
        EventStore $events,
        ProjectionCatalog $catalog,
        private array $families = [],
        private array $dependencies = [],
    ) {
        parent::__construct($memory, $transactions, $events, $catalog);
    }

    public function processOne(?string $family = null): bool
    {
        $handlers = $this->handlers($this->catalog->definitions(enabledOnly: true)) + $this->families;
        if (null !== $family && !isset($handlers[$family])) {
            throw new \LogicException("Unknown refresh family: {$family}");
        }
        return $this->memory->processOne(
            null === $family ? $handlers : [$family => $handlers[$family]],
            dependencies: $this->dependencies,
        );
    }

    public function drain(?string $family = null): int
    {
        $count = 0;
        while ($this->processOne($family)) {
            ++$count;
        }
        return $count;
    }
}
