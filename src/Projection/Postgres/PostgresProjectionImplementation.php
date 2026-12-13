<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\EventStore\EventStore;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\DbalUnitOfWork;

final readonly class PostgresProjectionImplementation implements ProjectionImplementationInterface
{
    private DbalTransactionManager $transactions;

    public function __construct(Connection $connection)
    {
        $this->transactions = new DbalTransactionManager($connection);
    }

    public static function registerServices(ContainerBuilder $container): void
    {
        PostgresProjectionServices::register($container);
    }

    public function transactions(): DbalTransactionManager
    {
        return $this->transactions;
    }

    public function createRefresh(
        EventStore $events,
        ProjectionCatalog $catalog,
        int $batchSize = PostgresProjectionRefresh::DEFAULT_TRAVERSAL_BATCH_SIZE,
    ): PostgresProjectionRefresh {
        return new PostgresProjectionRefresh(
            new PostgresCacheRefresh(new DbalUnitOfWork([], $this->transactions)),
            $this->transactions(),
            $events,
            $catalog,
            $batchSize,
        );
    }
}
