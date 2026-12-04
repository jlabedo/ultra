<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\EventStore\EventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;

final readonly class PostgresProjectionRefresh extends ProjectionRefresh
{
    public const string ROUTE = 'ultra.projection.refresh.handler';

    public function __construct(
        private PostgresCacheRefresh $postgres,
        TransactionManager $transactions,
        EventStore $events,
        ProjectionCatalog $catalog,
        string $family,
        int $batchSize = 100,
    ) {
        parent::__construct($postgres, $transactions, $events, $catalog, $family, $batchSize);
    }

    /** @param array<string, RefreshWork> $families */
    public function worker(array $families = []): RefreshWorker
    {
        if (isset($families[$this->family])) {
            throw new \LogicException('The projection refresh family is reserved: ' . $this->family);
        }
        return $this->postgres->worker([$this->family => $this] + $families);
    }
}
