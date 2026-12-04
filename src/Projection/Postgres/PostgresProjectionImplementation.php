<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\EventStore\EventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;
use Ultra\UnitOfWork\DbalTransactionManager;

final class PostgresProjectionImplementation implements ProjectionImplementationInterface
{
    public const string DEFAULT_TABLE_PREFIX = 'projection_';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public static function registerServices(ContainerBuilder $container): void
    {
        PostgresProjectionServices::register($container);
    }

    public function transactions(): DbalTransactionManager
    {
        return new DbalTransactionManager($this->connection);
    }

    public function createRefreshQueue(
        UltraNormalizer $normalizer,
        string $tablePrefix = PostgresAsyncQueue::DEFAULT_TABLE_PREFIX,
        string $queueName = 'cache-refresh',
    ): PostgresAsyncQueue {
        return new PostgresAsyncQueue(
            $this->connection,
            new MapperAsyncEnvelopeCodec($normalizer),
            queueName: $queueName,
            tablePrefix: $tablePrefix,
            clock: $this->clock,
        );
    }

    public function createCache(PostgresAsyncQueue $queue): PostgresCacheRefresh
    {
        return new PostgresCacheRefresh($this->connection, $queue, PostgresProjectionRefresh::ROUTE);
    }

    public function createRefresh(
        PostgresAsyncQueue $queue,
        EventStore $events,
        ProjectionCatalog $catalog,
        int $batchSize = 100,
    ): PostgresProjectionRefresh {
        return new PostgresProjectionRefresh(
            $this->createCache($queue),
            $this->transactions(),
            $events,
            $catalog,
            'projection:' . $this->tablePrefix,
            $batchSize,
        );
    }
}
