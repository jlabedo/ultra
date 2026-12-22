<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionDefinition;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\Projection\ProjectionHandlerDefinition;
use Ultra\Projection\ProjectionRuntime;
use Ultra\UnitOfWork\UnitOfWork;

final class ProjectionCompilerPass implements CompilerPassInterface
{
    public const string RUNTIME_PREFIX = 'ultra.projection.runtime.';

    public function process(ContainerBuilder $container): void
    {
        $families = CacheFamilyCompilerPass::handlers($container);
        $runtimes = [];
        $definitions = [];
        $routes = [];
        $defaultMode = $container->hasParameter(ProjectionExtension::DEFAULT_MODE_PARAMETER)
            ? $container->getParameter(ProjectionExtension::DEFAULT_MODE_PARAMETER)
            : 'asynchronous';
        $defaultSynchronous = match ($defaultMode) {
            'asynchronous' => false,
            'synchronous' => true,
            default => throw new \InvalidArgumentException(
                'The default projection mode must be asynchronous or synchronous.',
            ),
        };

        foreach (array_keys($container->findTaggedServiceIds(TagNames::PROJECTION)) as $serviceId) {
            $projection = $container->findDefinition($serviceId);
            $class = $projection->getClass();
            if (null === $class || !class_exists($class)) {
                throw new \LogicException('Projection services must declare a class.');
            }
            $metadata = ProjectionDefinition::fromClass($class, $defaultSynchronous);
            if (isset($families[$metadata->projectionId]) || isset($definitions[$metadata->projectionId])) {
                throw new \LogicException('Duplicate projection or cache family ' . $metadata->projectionId);
            }
            $runtimeId = self::RUNTIME_PREFIX . $serviceId;
            $metadataId = 'ultra.projection.definition.' . $serviceId;
            $container->setDefinition($metadataId, $this->compileMetadata($metadata));
            $container
                ->register($runtimeId, ProjectionRuntime::class)
                ->setArguments([
                    new Reference($serviceId),
                    new Reference(UltraNormalizer::class),
                    new Reference($metadataId),
                    new Reference(UnitOfWork::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                ]);

            $definitions[$metadata->projectionId] = new Reference($metadataId);
            $runtimes[$metadata->projectionId] = new Reference($runtimeId);
            foreach ($metadata->handledEventTypes() as $type) {
                $routes[$type][$metadata->projectionId] = $metadata->partitionDimension;
            }
        }

        $container->setParameter(CacheFamilyCompilerPass::PROJECTIONS, array_fill_keys(array_keys($definitions), true));
        $container
            ->register(ProjectionCatalog::class, ProjectionCatalog::class)
            ->setFactory([ProjectionCatalog::class, 'fromCompiled'])
            ->setArguments([
                array_fill_keys(array_keys($definitions), true),
                $routes,
                new ServiceLocatorArgument($definitions),
                new ServiceLocatorArgument($runtimes),
                new Reference(ProjectionExecutionFilter::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);
    }

    private function compileMetadata(ProjectionDefinition $projection): Definition
    {
        $handlers = [];
        foreach ($projection->handledEventTypes() as $eventType) {
            $handler = $projection->handlerFor($eventType);
            assert(null !== $handler, 'A declared projection event type must have handler metadata.');
            $handlers[$eventType] = new Definition(ProjectionHandlerDefinition::class, [
                $handler->eventType,
                $handler->eventClass,
                $handler->method,
                $handler->secondParameterType,
            ]);
        }

        return new Definition(ProjectionDefinition::class, [
            $projection->projectionId,
            $projection->partitionDimension,
            $projection->flushMethod,
            $handlers,
            $projection->synchronous,
        ]);
    }
}
