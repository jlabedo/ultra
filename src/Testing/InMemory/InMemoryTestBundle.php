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

final class InMemoryTestBundle implements BundleInterface, ContainerExtension
{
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

        $container->setAlias(EventStore::class, InMemoryEventStore::class);
        $container->setAlias(ProjectionImplementationInterface::class, InMemoryProjectionImplementation::class);
        $container->setAlias(AsyncMessageSender::class, InMemoryQueue::class);
        $container->setAlias(AsyncMessageReceiver::class, InMemoryQueue::class);
        $container->setAlias(DirtyKeyTracker::class, InMemoryDirtyKeyTracker::class);
        $container->setAlias(CoordinatorLease::class, InMemoryCoordinatorLease::class);
        $container->setAlias(Activator::class, InMemoryActivator::class);
        $container->setAlias(RefreshPublication::class, InMemoryRefreshPublication::class);
    }
}
