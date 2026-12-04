<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshWake;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;

/** @internal Wiring for the PostgreSQL asynchronous projection entry points. */
final class PostgresProjectionServices
{
    public const string QUEUE = 'ultra.projection.refresh.queue';
    public const string CONSUMER = 'ultra.projection.refresh.consumer';

    public static function register(ContainerBuilder $container): void
    {
        $container
            ->register('ultra.projection.refresh.message', RefreshWake::class)
            ->addResourceTag('ultra_mapper.normalizable');
        $implementation = new Reference(ProjectionImplementationInterface::class);
        $container->register(
            PostgresCacheRefreshSchema::class,
            PostgresCacheRefreshSchema::class,
        )->addTag('ultra.schema.fragment', ['method' => 'definition']);
        if (!$container->has(TransactionManager::class)) {
            $container
                ->register(TransactionManager::class, DbalTransactionManager::class)
                ->setFactory([$implementation, 'transactions']);
        }
        $queueSchema = 'ultra.async_queue.postgres.schema';
        if (!$container->has($queueSchema)) {
            $container->register($queueSchema, PostgresAsyncQueueSchema::class)->addTag('ultra.schema.fragment', [
                'method' => 'definition',
            ]);
        }
        $prefix =
            $container->findDefinition($queueSchema)->getArguments()[0] ?? PostgresAsyncQueue::DEFAULT_TABLE_PREFIX;
        $container
            ->register(self::QUEUE, PostgresAsyncQueue::class)
            ->setFactory([$implementation, 'createRefreshQueue'])
            ->setArguments([new Reference(UltraNormalizer::class), $prefix]);
        $container
            ->register(CacheRefresh::class, PostgresCacheRefresh::class)
            ->setFactory([$implementation, 'createCache'])
            ->setArguments([new Reference(self::QUEUE)]);
        $refresh = new Reference(PostgresProjectionRefresh::class);
        $container
            ->register(PostgresProjectionRefresh::class, PostgresProjectionRefresh::class)
            ->setFactory([$implementation, 'createRefresh'])
            ->setArguments([
                new Reference(self::QUEUE),
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionCatalog::class),
            ])
            ->setPublic(true);
        $families = [];
        foreach ($container->findTaggedServiceIds('ultra.cache_refresh.work') as $id => $tags) {
            foreach ($tags as $tag) {
                $family = $tag['family'] ?? null;
                if (!is_string($family) || '' === $family || isset($families[$family])) {
                    throw new \LogicException('Each cache refresh handler requires a unique family.');
                }
                $families[$family] = new Reference($id);
            }
        }
        $container
            ->register(PostgresProjectionRefresh::ROUTE, RefreshWorker::class)
            ->setFactory([$refresh, 'worker'])
            ->setArguments([$families]);
        $handlers = ServiceLocatorTagPass::register($container, [
            PostgresProjectionRefresh::ROUTE => new Reference(PostgresProjectionRefresh::ROUTE),
        ]);
        $container
            ->register(self::CONSUMER, QueueWorker::class)
            ->setArguments([new Reference(self::QUEUE), $handlers])
            ->addTag(TagNames::QUEUE_WORKER, ['name' => 'cache-refresh'])
            ->setPublic(true);
        $container->setAlias(ProjectionRefresh::class, PostgresProjectionRefresh::class);
        if (class_exists(Command::class)) {
            $container
                ->register(RegisterProjectionCommand::class, RegisterProjectionCommand::class)
                ->setArguments([$refresh])
                ->addTag('console.command');
        }
    }
}
