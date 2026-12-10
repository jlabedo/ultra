<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionDefinition;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\Projection\ProjectionHandlerDefinition;
use Ultra\Projection\ProjectionRuntime;
use Ultra\UnitOfWork\TagNames as UnitOfWorkTags;
use Ultra\UnitOfWork\TransactionalUnitOfWorkRunner;

final class ProjectionCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $runtimes = [];
        $definitions = [];

        foreach (array_keys($container->findTaggedServiceIds(TagNames::PROJECTION)) as $serviceId) {
            $projection = $container->findDefinition($serviceId);
            $class = $projection->getClass();
            if (null === $class || !class_exists($class)) {
                throw new \LogicException('Projection services must declare a class.');
            }
            $metadata = ProjectionDefinition::fromClass($class);
            if ($metadata->synchronous) {
                $projection->clearTag(UnitOfWorkTags::UNIT_OF_WORK);
            }
            $runtimeId = 'ultra.projection.runtime.' . $serviceId;
            $metadataId = 'ultra.projection.definition.' . $serviceId;
            $container->setDefinition($metadataId, $this->compileMetadata($metadata));
            $container
                ->register($runtimeId, ProjectionRuntime::class)
                ->setArguments([
                    new Reference($serviceId),
                    new Reference(UltraNormalizer::class),
                    new Reference($metadataId),
                    $metadata->synchronous
                        ? null
                        : new Reference(
                            TransactionalUnitOfWorkRunner::class,
                            ContainerBuilder::NULL_ON_INVALID_REFERENCE,
                        ),
                ]);

            $definitions[$metadata->projectionId] = new Reference($metadataId);
            $runtimes[$metadata->projectionId] = new ServiceClosureArgument(new Reference($runtimeId));
        }

        $container
            ->register(ProjectionCatalog::class, ProjectionCatalog::class)
            ->setFactory([ProjectionCatalog::class, 'fromCompiled'])
            ->setArguments([
                $definitions,
                $runtimes,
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
