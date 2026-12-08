<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\EventStore\EventStore;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectionCatalog;
use Ultra\UnitOfWork\DbalTransactionManager;

final class PostgresProjectionImplementation implements ProjectionImplementationInterface
{
    public const string DEFAULT_TABLE_PREFIX = 'projection_';

    private ?PostgresCacheRefresh $cache = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
    ) {}

    public static function registerServices(ContainerBuilder $container): void
    {
        PostgresProjectionServices::register($container);
    }

    public function transactions(): DbalTransactionManager
    {
        return new DbalTransactionManager($this->connection);
    }

    public function createCache(): PostgresCacheRefresh
    {
        return $this->cache ??= new PostgresCacheRefresh($this->connection);
    }

    public function createRefresh(
        EventStore $events,
        ProjectionCatalog $catalog,
        int $batchSize = 100,
    ): PostgresProjectionRefresh {
        return new PostgresProjectionRefresh(
            $this->createCache(),
            $this->transactions(),
            $events,
            $catalog,
            $this->tablePrefix,
            $batchSize,
        );
    }
}
