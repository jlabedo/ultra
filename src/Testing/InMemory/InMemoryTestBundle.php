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
        $container
            ->register(InMemoryTestSession::class, InMemoryTestSession::class)
            ->setFactory([InMemoryTestSession::class, 'current']);

        $session = new Reference(InMemoryTestSession::class);
        $container
            ->register(ProjectionExecutionFilter::class, InMemoryProjectionExecutionFilter::class)
            ->setFactory([$session, 'projectionFilter']);
        $container
            ->register(InMemoryEventStore::class, InMemoryEventStore::class)
            ->setFactory([$session, 'eventStore']);
        $container
            ->register(InMemoryProjectionImplementation::class, InMemoryProjectionImplementation::class)
            ->setFactory([$session, 'projections']);
        $container->register(InMemoryQueue::class, InMemoryQueue::class)->setFactory([$session, 'queue']);
        $container
            ->register(InMemoryDirtyKeyTracker::class, InMemoryDirtyKeyTracker::class)
            ->setFactory([$session, 'dirtyKeys']);
        $container
            ->register(InMemoryCoordinatorLease::class, InMemoryCoordinatorLease::class)
            ->setFactory([$session, 'leases']);
        $container->register(InMemoryActivator::class, InMemoryActivator::class)->setFactory([$session, 'activator']);
        $container
            ->register(InMemoryRefreshPublication::class, InMemoryRefreshPublication::class)
            ->setFactory([$session, 'refreshPublication']);
        $container
            ->register(InMemoryRowDatabase::class, InMemoryRowDatabase::class)
            ->setFactory([$session, 'rowDatabase']);
        $container
            ->register(InMemoryTransactionManager::class)
            ->setDecoratedService(
                TransactionManager::class,
                invalidBehavior: ContainerBuilder::IGNORE_ON_INVALID_REFERENCE,
            )
            ->setArguments([new Reference('.inner'), $session]);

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
