<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\EventStore\EventStore;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Transaction\TransactionManager;

final readonly class InMemoryProjectionImplementation implements ProjectionImplementationInterface
{
    public function __construct(
        private InMemoryStorage $storage = new InMemoryStorage(),
    ) {}

    public static function registerServices(ContainerBuilder $container): void
    {
        $refresh = InMemoryProjectionRefresh::class;
        $container
            ->register($refresh, $refresh)
            ->setFactory([new Reference(ProjectionImplementationInterface::class), 'createRefresh'])
            ->setArguments([
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionCatalog::class),
                new Reference(TransactionManager::class),
            ]);
        $container->setAlias(ProjectionRefresh::class, $refresh);
        $container
            ->register(RefreshTracking::class, RefreshTracking::class)
            ->setFactory([new Reference($refresh), 'tracking']);
        $container->setAlias('ultra.projection.refresh.consumer', $refresh)->setPublic(true);
    }

    public function createRefresh(
        EventStore $events,
        ProjectionCatalog $catalog,
        TransactionManager $transactions,
    ): InMemoryProjectionRefresh {
        if (!$transactions instanceof InMemoryTransactionManager) {
            $transactions = new InMemoryTransactionManager($this->storage, $transactions);
        }
        return new InMemoryProjectionRefresh(
            new InMemoryCacheRefresh($this->storage, $transactions),
            $transactions,
            $events,
            $catalog,
        );
    }
}
