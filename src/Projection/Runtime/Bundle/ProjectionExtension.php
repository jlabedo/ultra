<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\EventStore;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\Command\ProjectionSegmentsCommand;
use Ultra\Projection\Bundle\Command\RebuildProjectionCommand;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionEntryPointCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionPersistenceCompilerPass;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRefresh;
use Ultra\UnitOfWork\TransactionManagerDefaultsPass;

final class ProjectionExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(Projection::class, static function (ChildDefinition $definition): void {
            $definition->addTag(TagNames::PROJECTION);
        });

        $container
            ->register(ProjectingEventStore::class, ProjectingEventStore::class)
            ->setDecoratedService(EventStore::class, null, 100)
            ->setArguments([
                new Reference(ProjectingEventStore::class . '.inner'),
                new Reference(ProjectionRefresh::class),
            ])
            ->addTag(ProjectionEntryPointCompilerPass::TAG);
        $container->register(ProjectionRebuilder::class)->setArguments([new Reference(ProjectionRefresh::class)]);
        $this->registerConsoleCommands($container);

        $container->addCompilerPass(new ProjectionEntryPointCompilerPass(), priority: 75);
        $container->addCompilerPass(new ProjectionCompilerPass(), priority: -20);

        $container->addCompilerPass(new TransactionManagerDefaultsPass());
        $container->addCompilerPass(new ProjectionPersistenceCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    private function registerConsoleCommands(ContainerBuilder $container): void
    {
        if (!class_exists(Command::class)) {
            return;
        }

        $container
            ->register(ProjectionSegmentsCommand::class)
            ->setArguments([new Reference(ProjectionRefresh::class)])
            ->addTag('console.command')
            ->addTag(ProjectionEntryPointCompilerPass::TAG);
        $container
            ->register(RebuildProjectionCommand::class)
            ->setArguments([
                new Reference(ProjectionCatalog::class),
                new Reference(ProjectionRebuilder::class),
            ])
            ->addTag('console.command')
            ->addTag(ProjectionEntryPointCompilerPass::TAG);
    }
}
