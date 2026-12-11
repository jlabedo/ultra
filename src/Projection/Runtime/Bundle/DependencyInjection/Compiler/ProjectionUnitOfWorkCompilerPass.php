<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Projection\Bundle\TagNames;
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
        $projections = array_keys($container->findTaggedServiceIds(TagNames::PROJECTION));
        if ([] === $projections) {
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

        foreach ($projections as $id) {
            $container->getDefinition($id)->clearTag(UnitOfWorkTags::UNIT_OF_WORK);
            $container->getDefinition(ProjectionCompilerPass::RUNTIME_PREFIX . $id)->setArgument(
                '$batchRunner',
                new Reference(self::RUNNER),
            );
        }
    }
}
