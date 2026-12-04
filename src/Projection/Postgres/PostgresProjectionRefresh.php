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
        string $tablePrefix,
        int $batchSize = 100,
    ) {
        $namespace = PostgresProjectionImplementation::DEFAULT_TABLE_PREFIX === $tablePrefix
            ? 'projection'
            : 'projection[' . rawurlencode($tablePrefix) . ']';
        parent::__construct(
            $postgres,
            $transactions,
            $events,
            $catalog,
            $namespace,
            $batchSize,
            'projection:' . $tablePrefix,
        );
    }

    /** @param array<string, RefreshWork> $families */
    public function worker(
        array $families = [],
        int $maxPagesPerWake = RefreshWorker::DEFAULT_PAGES_PER_WAKE,
    ): RefreshWorker {
        $handlers = $this->handlers($this->catalog->definitions());
        foreach ($families as $family => $handler) {
            if (isset($handlers[$family])) {
                throw new \LogicException('The projection refresh family is reserved: ' . $family);
            }
            $handlers[$family] = $handler;
        }
        return $this->postgres->worker($handlers, maxPagesPerWake: $maxPagesPerWake);
    }
}
