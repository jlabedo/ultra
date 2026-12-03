<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\EventStore\EventStore;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\Command\ListSegmentsCommand;
use Ultra\Projection\Bundle\Command\RebuildProjectionCommand;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionDefaultsCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionEntryPointCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionPersistenceCompilerPass;
use Ultra\Projection\Coordination\ProjectionActivatorInterface;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\Coordination\ProjectionActivityRecorder;
use Ultra\Projection\Coordination\ProjectionCoordinator;
use Ultra\Projection\Coordination\ProjectionScalingPolicyInterface;
use Ultra\Projection\MessageHandling\ProjectionMessageHandler;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionSegmentRepositoryInterface;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\TransactionManagerDefaultsPass;

final class ProjectionExtension implements ContainerExtension
{
    /** Projection-private service id for the coordinator's dirty-key tracker. */
    public const string DIRTY_KEY_TRACKER_ID = 'ultra.projection.coordination.dirty_key_tracker';

    /** Projection-private service id for the coordinator's lease. */
    public const string COORDINATOR_LEASE_ID = 'ultra.projection.coordination.coordinator_lease';

    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(Projection::class, static function (ChildDefinition $definition): void {
            $definition->addTag(TagNames::PROJECTION);
        });

        $factory = new Reference(ProjectionImplementationInterface::class);

        $container->register(ProjectionStateRepository::class)->setFactory([$factory, 'createStateRepository']);

        $container
            ->register(ProjectionSegmentRepositoryInterface::class)
            ->setFactory([$factory, 'createSegmentRepository']);

        // Registered under projection-private ids (not the generic interface
        // ids) so an application can bind its own DirtyKeyTracker /
        // CoordinatorLease for unrelated derived read models without colliding
        // with the projection coordinator's instances.
        $container
            ->register(self::DIRTY_KEY_TRACKER_ID, DirtyKeyTracker::class)
            ->setFactory([$factory, 'createDirtyKeyTracker']);

        $container
            ->register(self::COORDINATOR_LEASE_ID, CoordinatorLease::class)
            ->setFactory([$factory, 'createCoordinatorLease']);

        $container
            ->register(ProjectionActivity::class, ProjectionActivity::class)
            ->setArguments([
                new Reference(self::DIRTY_KEY_TRACKER_ID),
                new Reference(ProjectionExecutionFilter::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);

        $container
            ->register(ProjectionActivityRecorder::class, ProjectionActivityRecorder::class)
            ->setArguments([
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionActivity::class),
                new Reference(self::COORDINATOR_LEASE_ID),
                new Reference(ProjectionActivatorInterface::class),
            ]);

        $container
            ->register(ProjectingEventStore::class, ProjectingEventStore::class)
            ->setDecoratedService(EventStore::class, null, 100)
            ->setArguments([
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionActivityRecorder::class),
                new Reference(TransactionManager::class),
                new Reference(ProjectionStateRepository::class),
            ])
            ->addTag(ProjectionEntryPointCompilerPass::TAG);

        $container
            ->register(ProjectionRunner::class, ProjectionRunner::class)
            ->setArguments([
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionSegmentRepositoryInterface::class),
                new Reference(TransactionManager::class),
                new Reference(ProjectionActivity::class),
                new Reference(ProjectionStateRepository::class),
            ]);

        $container
            ->register(ProjectionRebuilder::class)
            ->setArguments([
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionSegmentRepositoryInterface::class),
                new Reference(ProjectionStateRepository::class),
                new Reference(TransactionManager::class),
                new Reference(ProjectionRunner::class),
            ]);

        $container
            ->register(ProjectionCoordinator::class, ProjectionCoordinator::class)
            ->setAutowired(true)
            ->setArguments([
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionRunner::class),
                new Reference(ProjectionActivity::class),
                new Reference(self::COORDINATOR_LEASE_ID),
                new Reference(ProjectionActivatorInterface::class),
                new Reference(ProjectionScalingPolicyInterface::class),
            ]);

        $this->registerConsoleCommands($container);
        $this->registerMessageHandlingIntegration($container);

        $container->addCompilerPass(new ProjectionEntryPointCompilerPass(), priority: 75);
        $container->addCompilerPass(new ProjectionCompilerPass(), priority: -20);
        $container->addCompilerPass(new ProjectionDefaultsCompilerPass());
        $container->addCompilerPass(new TransactionManagerDefaultsPass());
        $container->addCompilerPass(new ProjectionPersistenceCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    private function registerConsoleCommands(ContainerBuilder $container): void
    {
        if (!class_exists(Command::class)) {
            return;
        }

        $container
            ->register(ListSegmentsCommand::class, ListSegmentsCommand::class)
            ->setArguments([new Reference(ProjectionSegmentRepositoryInterface::class)])
            ->addTag('console.command')
            ->addTag(ProjectionEntryPointCompilerPass::TAG);

        $container
            ->register(RebuildProjectionCommand::class)
            ->setArguments([
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionRebuilder::class),
                new Reference(ProjectionRunner::class),
            ])
            ->addTag('console.command')
            ->addTag(ProjectionEntryPointCompilerPass::TAG);
    }

    private function registerMessageHandlingIntegration(ContainerBuilder $container): void
    {
        if (!interface_exists('Ultra\MessageHandling\MediatorInterface')) {
            return;
        }

        $container
            ->register(ProjectionMessageHandler::class, ProjectionMessageHandler::class)
            ->setArguments([
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionRunner::class),
                new Reference(ProjectionCoordinator::class),
            ])
            ->addTag('ultra.message_handler', ['method' => 'handleWakeProjectionCoordinator'])
            ->addTag('ultra.message_handler', ['method' => 'handleRunProjectionSegment'])
            ->addTag(ProjectionEntryPointCompilerPass::TAG);
    }
}
