<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\EventStore\EventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;

final readonly class PostgresProjectionRefresh extends ProjectionRefresh
{
    public function __construct(
        private PostgresCacheRefresh $postgres,
        TransactionManager $transactions,
        EventStore $events,
        ProjectionCatalog $catalog,
        int $batchSize = self::DEFAULT_TRAVERSAL_BATCH_SIZE,
    ) {
        parent::__construct($postgres, $transactions, $events, $catalog, $batchSize);
    }

    /**
     * @param array<array-key, TargetedRefresh|Traversal> $families
     * @param array<array-key, list<string>> $dependencies
     */
    public function worker(array $families = [], array $dependencies = []): RefreshWorker
    {
        $handlers = $this->handlers($this->catalog->definitions());
        foreach ($families as $family => $handler) {
            if (isset($handlers[$family])) {
                throw new \LogicException('The projection refresh family is reserved: ' . $family);
            }
            $handlers[$family] = $handler;
        }
        return $this->postgres->worker($handlers, dependencies: $dependencies);
    }
}
