<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshUnitOfWork;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\Projection\Bundle\CacheMaterialization;
use Ultra\Projection\ProjectingEventStore;
use Ultra\UnitOfWork\TagNames;
use Ultra\UnitOfWork\UnitOfWork;

/** @internal Drain refreshes after all source writes in the shared application flush. */
final class ProjectionUnitOfWorkCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(CacheRefresh::class) || !$container->hasDefinition(UnitOfWork::class)) {
            return;
        }

        $families = array_map(strval(...), array_keys(CacheFamilyCompilerPass::handlers($container)));
        if ([] !== $families) {
            $container
                ->register(CacheMaterialization::class, CacheMaterialization::class)
                ->setArguments([$families, new Reference(UnitOfWork::class)]);
            $container
                ->findDefinition(CacheRefresh::class)
                ->setConfigurator([new Reference(CacheMaterialization::class), 'configure']);
        }

        $container
            ->register(RefreshUnitOfWork::class, RefreshUnitOfWork::class)
            ->setArguments([
                new Reference(CacheRefresh::class),
                new TaggedIteratorArgument(TagNames::UNIT_OF_WORK, exclude: [RefreshUnitOfWork::class]),
            ])
            ->addTag(TagNames::UNIT_OF_WORK, ['priority' => PHP_INT_MIN]);

        if (
            $container->hasDefinition(ProjectingEventStore::class)
            && $container->hasDefinition(EventStoreUnitOfWork::class)
        ) {
            $direct = new Reference(EventStoreUnitOfWork::class . '.inner');
            $buffered = new Definition(ProjectingEventStore::class)->setFactory([$direct, 'buffered']);
            $container->getDefinition(EventStoreUnitOfWork::class)->setArgument(0, $buffered);
        }
    }
}
