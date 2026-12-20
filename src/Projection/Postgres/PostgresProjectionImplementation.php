<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\EventStore\EventStore;
use Ultra\Postgres\Session;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

final readonly class PostgresProjectionImplementation implements ProjectionImplementationInterface
{
    public function __construct(
        private Session $connection,
    ) {}

    public static function registerServices(ContainerBuilder $container): void
    {
        PostgresProjectionServices::register($container);
    }

    public function transactions(): TransactionManager
    {
        return $this->connection->transactions();
    }

    public function createCache(?UnitOfWork $unitOfWork = null): PostgresCacheRefresh
    {
        return new PostgresCacheRefresh($this->connection, $unitOfWork);
    }

    public function createRefresh(
        EventStore $events,
        ProjectionCatalog $catalog,
        int $batchSize = PostgresProjectionRefresh::DEFAULT_TRAVERSAL_BATCH_SIZE,
    ): PostgresProjectionRefresh {
        return new PostgresProjectionRefresh(
            $this->createCache(),
            $this->transactions(),
            $events,
            $catalog,
            $batchSize,
        );
    }
}
