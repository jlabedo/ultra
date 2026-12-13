<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshUnitOfWork;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\Projection\Bundle\CacheMaterialization;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\CompositeUnitOfWork;
use Ultra\UnitOfWork\TagNames as UnitOfWorkTags;
use Ultra\UnitOfWork\TransactionalUnitOfWorkRunner;

/** @internal */
final class ProjectionUnitOfWorkCompilerPass implements CompilerPassInterface
{
    private const string UNIT_OF_WORK = 'projection';
    private const string RUNNER = 'ultra.projection.unit_of_work_runner';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(CacheRefresh::class) && $container->hasDefinition(CompositeUnitOfWork::class)) {
            $this->wireApplicationFlush($container);
        }
        $projections = array_keys($container->findTaggedServiceIds(TagNames::PROJECTION));
        $families = array_map(strval(...), array_keys(CacheFamilyCompilerPass::handlers($container)));
        if ([] === $projections && [] === $families) {
            return;
        }

        if (!$container->has(self::UNIT_OF_WORK)) {
            $container->register(self::UNIT_OF_WORK, CompositeUnitOfWork::class)->setArguments([[]]);
        }
        $container
            ->findDefinition(self::UNIT_OF_WORK)
            ->clearTag(UnitOfWorkTags::UNIT_OF_WORK)
            ->addTag(TagNames::UNIT_OF_WORK);
        $container
            ->register(self::RUNNER, TransactionalUnitOfWorkRunner::class)
            ->setArguments([
                new Reference(self::UNIT_OF_WORK),
                new Reference(TransactionManager::class),
            ]);

        if ([] !== $families) {
            $container
                ->register(CacheMaterialization::class, CacheMaterialization::class)
                ->setArguments([$families, new Reference(self::RUNNER)]);
            $container
                ->findDefinition(CacheRefresh::class)
                ->setConfigurator([new Reference(CacheMaterialization::class), 'configure']);
        }

        foreach ($projections as $id) {
            $container->getDefinition($id)->clearTag(UnitOfWorkTags::UNIT_OF_WORK);
            $container->getDefinition(ProjectionCompilerPass::RUNTIME_PREFIX . $id)->setArgument(
                '$batchRunner',
                new Reference(self::RUNNER),
            );
        }
    }

    private function wireApplicationFlush(ContainerBuilder $container): void
    {
        $root = $container->getDefinition(CompositeUnitOfWork::class);
        $sources = new Definition(CompositeUnitOfWork::class, $root->getArguments());
        $queue = new Definition(RefreshUnitOfWork::class, [new Reference(CacheRefresh::class)]);
        $root->setArguments([[$sources, $queue]]);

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
