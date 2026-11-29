<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\BundleInterface;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\Coordination\InMemory\InMemoryActivator;
use Ultra\Coordination\InMemory\InMemoryCoordinatorLease;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Lease\Activator;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Refresh\RefreshPublication;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\Transaction\TransactionManager;

final class InMemoryTestBundle implements BundleInterface, ContainerExtension
{
    public const string ACTIVATE_SYNCHRONOUS_PROJECTIONS = 'ultra.testing.in_memory.activate_synchronous_projections';

    private static ?InMemoryStorage $storage = null;

    public static function startStorage(): InMemoryStorage
    {
        return self::$storage = new InMemoryStorage();
    }

    public static function storage(): InMemoryStorage
    {
        return (
            self::$storage ?? throw new \LogicException(
                'Start an Ultra in-memory test session before accessing its stores.',
            )
        );
    }

    public static function endStorage(): void
    {
        self::$storage = null;
    }

    /** Disable automatic execution for the rest of the current test. */
    public static function disableProjections(string ...$projectionIds): void
    {
        InMemoryProjectionExecutionFilter::forStorage(self::storage())->disable(...$projectionIds);
    }

    /** @internal */
    public static function rowDatabase(InMemoryStorage $storage): InMemoryRowDatabase
    {
        return $storage->getOrCreate(InMemoryRowDatabase::class, static fn() => new InMemoryRowDatabase());
    }

    public function boot(): void {}

    public function shutdown(): void {}

    public function getName(): string
    {
        return 'InMemoryTestBundle';
    }

    public function getPath(): string
    {
        return __DIR__;
    }

    public function setContainer(?ContainerInterface $container): void {}

    public function getContainerExtension(): null
    {
        return null;
    }

    public function build(ContainerBuilder $container): void
    {
        $container->register(InMemoryStorage::class, InMemoryStorage::class)->setFactory([self::class, 'storage']);

        $storage = new Reference(InMemoryStorage::class);
        $container
            ->register(ProjectionExecutionFilter::class, InMemoryProjectionExecutionFilter::class)
            ->setFactory([InMemoryProjectionExecutionFilter::class, 'forStorage'])
            ->setArguments([$storage]);
        foreach ([
            InMemoryEventStore::class,
            InMemoryProjectionImplementation::class,
            InMemoryQueue::class,
            InMemoryDirtyKeyTracker::class,
            InMemoryCoordinatorLease::class,
            InMemoryActivator::class,
            InMemoryRefreshPublication::class,
        ] as $adapter) {
            $container->register($adapter, $adapter)->setAutowired(true)->setArgument('$storage', $storage);
        }
        $container
            ->register(InMemoryRowDatabase::class, InMemoryRowDatabase::class)
            ->setFactory([self::class, 'rowDatabase'])
            ->setArguments([$storage]);
        $container
            ->register(InMemoryTransactionManager::class)
            ->setDecoratedService(
                TransactionManager::class,
                invalidBehavior: ContainerBuilder::IGNORE_ON_INVALID_REFERENCE,
            )
            ->setArguments([$storage, new Reference('.inner')]);

        $container->setAlias(EventStore::class, InMemoryEventStore::class);
        $container->setAlias(ProjectionImplementationInterface::class, InMemoryProjectionImplementation::class);
        $container->setAlias(AsyncMessageSender::class, InMemoryQueue::class);
        $container->setAlias(AsyncMessageReceiver::class, InMemoryQueue::class);
        $container->setAlias(DirtyKeyTracker::class, InMemoryDirtyKeyTracker::class);
        $container->setAlias(CoordinatorLease::class, InMemoryCoordinatorLease::class);
        $container->setAlias(Activator::class, InMemoryActivator::class);
        $container->setAlias(RefreshPublication::class, InMemoryRefreshPublication::class);

        if (!$container->hasParameter(self::ACTIVATE_SYNCHRONOUS_PROJECTIONS)) {
            $container->setParameter(self::ACTIVATE_SYNCHRONOUS_PROJECTIONS, true);
        }
        $container
            ->register(SynchronousProjectionEventStore::class, SynchronousProjectionEventStore::class)
            ->setDecoratedService(
                ProjectingEventStore::class,
                invalidBehavior: ContainerBuilder::IGNORE_ON_INVALID_REFERENCE,
            )
            ->setArguments([
                new Reference('.inner'),
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionStateRepository::class),
                new Reference(ProjectionRebuilder::class),
                new Reference(TransactionManager::class),
                '%' . self::ACTIVATE_SYNCHRONOUS_PROJECTIONS . '%',
            ]);
    }
}
