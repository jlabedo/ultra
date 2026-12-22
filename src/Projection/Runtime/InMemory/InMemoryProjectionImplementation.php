<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\EventStore\EventStore;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

final readonly class InMemoryProjectionImplementation implements ProjectionImplementationInterface
{
    public function __construct(
        private InMemoryStorage $storage = new InMemoryStorage(),
    ) {}

    public static function registerServices(ContainerBuilder $container): void
    {
        $implementation = new Reference(ProjectionImplementationInterface::class);
        $transactionsId = 'ultra.projection.in_memory.transactions';
        $transactions = new Reference($transactionsId);
        $container
            ->register($transactionsId, InMemoryTransactionManager::class)
            ->setFactory([$implementation, 'transactions'])
            ->setArguments([new Reference(TransactionManager::class)]);

        // Capture memory snapshots before the application opens the SQL transaction.
        if ($container->hasDefinition(UnitOfWork::class)) {
            $container->getDefinition(UnitOfWork::class)->setArgument(1, $transactions);
        }

        if (!$container->has(InMemoryCacheRefresh::class)) {
            $container
                ->register(InMemoryCacheRefresh::class, InMemoryCacheRefresh::class)
                ->setFactory([$implementation, 'createCache'])
                ->setArguments([$transactions]);
        }
        if (!$container->has(CacheRefresh::class)) {
            $container->setAlias(CacheRefresh::class, InMemoryCacheRefresh::class);
        }
        $cache = new Reference(CacheRefresh::class);
        $container->register(RefreshTracking::class, RefreshTracking::class)->setFactory([$cache, 'tracking']);

        $refresh = InMemoryProjectionRefresh::class;
        $container
            ->register($refresh, $refresh)
            ->setArguments([
                $cache,
                $transactions,
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionCatalog::class),
                CacheFamilyCompilerPass::handlers($container),
                '%' . CacheFamilyCompilerPass::DEPENDENCIES . '%',
            ]);
        $container->setAlias(ProjectionRefresh::class, $refresh);
        $container->setAlias('ultra.projection.refresh.consumer', $refresh)->setPublic(true);
    }

    /** @internal Factory for the Symfony assembly. */
    public function transactions(TransactionManager $transactions): InMemoryTransactionManager
    {
        return $transactions instanceof InMemoryTransactionManager
            ? $transactions
            : new InMemoryTransactionManager($this->storage, $transactions);
    }

    /** @internal Factory for the Symfony assembly. */
    public function createCache(InMemoryTransactionManager $transactions): InMemoryCacheRefresh
    {
        return new InMemoryCacheRefresh($this->storage, $transactions);
    }

    public function createRefresh(
        EventStore $events,
        ProjectionCatalog $catalog,
        TransactionManager $transactions,
    ): InMemoryProjectionRefresh {
        $transactions = $this->transactions($transactions);

        return new InMemoryProjectionRefresh($this->createCache($transactions), $transactions, $events, $catalog);
    }
}
