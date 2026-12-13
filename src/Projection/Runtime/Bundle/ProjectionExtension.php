<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\Attribute\CacheFamily;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\EventStore;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionEntryPointCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionPersistenceCompilerPass;
use Ultra\Projection\Bundle\DependencyInjection\Compiler\ProjectionUnitOfWorkCompilerPass;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionRefresh;
use Ultra\UnitOfWork\TransactionManagerDefaultsPass;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class ProjectionExtension implements ContainerExtension
{
    public const string DEFAULT_MODE_PARAMETER = 'ultra.projection.default_mode';

    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(CacheFamily::class, static function (
            ChildDefinition $definition,
            CacheFamily $family,
        ): void {
            $definition->addTag(CacheFamilyCompilerPass::TAG, ['family' => $family->name]);
        });
        $container->addCompilerPass(new CacheFamilyCompilerPass(), priority: -21);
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

        $container->addCompilerPass(new ProjectionEntryPointCompilerPass(), priority: 75);
        $container->addCompilerPass(new ProjectionCompilerPass(), priority: -20);
        if (class_exists(UnitOfWorkExtension::class)) {
            $container->addCompilerPass(new ProjectionUnitOfWorkCompilerPass(), priority: -25);
        }

        $container->addCompilerPass(new TransactionManagerDefaultsPass());
        $container->addCompilerPass(new ProjectionPersistenceCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }
}
