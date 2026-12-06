<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshWake;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\CacheRefresh_Postgres\RefreshFamilyCommand;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;

/** @internal Wiring for the PostgreSQL asynchronous projection entry points. */
final class PostgresProjectionServices
{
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
        $queue = PostgresQueueStorage::sender($container, 'cache-refresh');
        $container->findDefinition((string) $queue)->addTag(TagNames::CONNECTION_PROVIDER);
        $container
            ->register(CacheRefresh::class, PostgresCacheRefresh::class)
            ->setFactory([$implementation, 'createCache'])
            ->setArguments([$queue]);
        $refresh = new Reference(PostgresProjectionRefresh::class);
        $container
            ->register(PostgresProjectionRefresh::class, PostgresProjectionRefresh::class)
            ->setFactory([$implementation, 'createRefresh'])
            ->setArguments([
                $queue,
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
            ->setArguments(
                $container->hasParameter('ultra.cache_refresh.max_pages_per_wake')
                    ? [$families, '%ultra.cache_refresh.max_pages_per_wake%']
                    : [$families],
            )
            ->setPublic(true);
        $container->setAlias(ProjectionRefresh::class, PostgresProjectionRefresh::class);
        if (class_exists(Command::class)) {
            foreach (['backfill', 'activate'] as $operation) {
                $name = 'ultra:cache-refresh:' . $operation;
                $container
                    ->register($name, RefreshFamilyCommand::class)
                    ->setArguments([
                        $name,
                        new Reference(CacheRefresh::class),
                        new Reference(PostgresProjectionRefresh::ROUTE),
                    ])
                    ->addTag('console.command', ['command' => $name]);
            }
            $container
                ->register(RegisterProjectionCommand::class, RegisterProjectionCommand::class)
                ->setArguments([$refresh])
                ->addTag('console.command');
        }
    }
}
