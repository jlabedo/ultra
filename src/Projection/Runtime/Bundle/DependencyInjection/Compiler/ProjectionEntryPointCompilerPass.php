<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Coordination\TagNames as CoordinationTagNames;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\Coordination\ProjectionCoordinator;
use Ultra\Projection\Coordination\ProjectionMaintenance;

/** @internal */
final class ProjectionEntryPointCompilerPass implements CompilerPassInterface
{
    public const string TAG = 'ultra.projection.entry_point';

    public function process(ContainerBuilder $container): void
    {
        if ([] !== $container->findTaggedServiceIds(TagNames::PROJECTION)) {
            $container
                ->register(ProjectionMaintenance::class, ProjectionMaintenance::class)
                ->setArguments([new Reference(ProjectionCoordinator::class)])
                ->addTag(CoordinationTagNames::MAINTENANCE, [
                    'id' => 'ultra.projections',
                    'priority' => 100,
                ]);

            return;
        }
        if ($container->has(ProjectionImplementationInterface::class)) {
            return;
        }

        // Without projection configuration these entry points would pull in the private projection services.
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $serviceId) {
            $container->removeDefinition($serviceId);
        }
    }
}
