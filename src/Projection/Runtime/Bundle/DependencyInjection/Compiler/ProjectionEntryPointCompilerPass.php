<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Bundle\TagNames;

/** @internal */
final class ProjectionEntryPointCompilerPass implements CompilerPassInterface
{
    public const string TAG = 'ultra.projection.entry_point';

    public function process(ContainerBuilder $container): void
    {
        $projections = $container->findTaggedServiceIds(TagNames::PROJECTION);
        if ([] !== $projections || $container->has(ProjectionImplementationInterface::class)) {
            $class = $container->findDefinition(ProjectionImplementationInterface::class)->getClass();
            if (
                null === $class
                || !class_exists($class)
                || !is_subclass_of($class, ProjectionImplementationInterface::class)
            ) {
                throw new \LogicException('Declare the class of the projection storage implementation.');
            }
            // class_exists excludes interfaces before invoking the backend factory.
            // @mago-expect analysis:possibly-static-access-on-interface
            $class::registerServices($container);
            return;
        }

        // Without projection configuration these entry points would pull in the private projection services.
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $serviceId) {
            $container->removeDefinition($serviceId);
        }
    }
}
