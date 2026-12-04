<?php

declare(strict_types=1);

namespace Ultra\Coordination\Symfony;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Coordination\Maintenance\QueueMaintenance;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;
use Ultra\Coordination\MessageHandling\MessageHandlingReadModelActivator;
use Ultra\Coordination\MessageHandling\ReadModelMessageHandler;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshMaintenance;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Symfony\Command\ReadModelWorkerCommand;
use Ultra\Coordination\TagNames;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\TagNames as MessageHandlingTagNames;

/** @internal */
final class ReadModelMaintenanceCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $models = [];
        if ($container->has('ultra.projection.refresh.consumer')) {
            $processOne = new Definition(\Closure::class)->setFactory([
                \Closure::class,
                'fromCallable',
            ])->setArguments([[new Reference('ultra.projection.refresh.consumer'), 'processOne']]);
            $this->addModel(
                $container,
                $models,
                'ultra.projection.refresh.consumer',
                ['id' => 'ultra.projections', 'priority' => 100],
                new Definition(QueueMaintenance::class, [$processOne]),
            );
        }
        $this->collectMaintenance($container, $models);
        $this->collectViews($container, $models);
        if ([] === $models) {
            return;
        }

        uasort($models, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
        // Symfony resolves the declared keys with the rest of the service arguments.
        $services = [];
        foreach ($models as $model) {
            $services[$model['declaredId']] = $model['maintenance'];
        }
        $container->register(ReadModelCoordinator::class, ReadModelCoordinator::class)->setArguments([$services]);

        if ($container->has(MediatorInterface::class)) {
            $container
                ->register(MessageHandlingReadModelActivator::class, MessageHandlingReadModelActivator::class)
                ->setArguments([new Reference(MediatorInterface::class)]);
            $container
                ->register(ReadModelMessageHandler::class, ReadModelMessageHandler::class)
                ->setArguments([new Reference(ReadModelCoordinator::class)])
                ->addTag(MessageHandlingTagNames::HANDLER, ['method' => 'handleWakeReadModelCoordinator']);
        }

        if (class_exists(Command::class)) {
            $container
                ->register(ReadModelWorkerCommand::class, ReadModelWorkerCommand::class)
                ->setArguments([new Reference(ReadModelCoordinator::class)])
                ->addTag('console.command');
        }
    }

    /** @param array<string, array{declaredId: string, service: string, priority: int, maintenance: Definition|Reference}> $models */
    private function collectMaintenance(ContainerBuilder $container, array &$models): void
    {
        /** @var array<string, list<array<array-key, mixed>>> $tagged */
        $tagged = $container->findTaggedServiceIds(TagNames::MAINTENANCE, true);
        foreach ($tagged as $serviceId => $tags) {
            $this->requireService($container, $serviceId, ReadModelMaintenance::class);
            foreach ($tags as $tag) {
                $this->addModel($container, $models, $serviceId, $tag, new Reference($serviceId));
            }
        }
    }

    /** @param array<string, array{declaredId: string, service: string, priority: int, maintenance: Definition|Reference}> $models */
    private function collectViews(ContainerBuilder $container, array &$models): void
    {
        /** @var array<string, list<array<array-key, mixed>>> $tagged */
        $tagged = $container->findTaggedServiceIds(TagNames::MATERIALIZED_VIEW, true);
        $owners = [];
        foreach ($tagged as $serviceId => $tags) {
            $this->requireService($container, $serviceId, RefreshHandler::class);
            foreach ($tags as $tag) {
                $worker = $container->getParameterBag()->resolveValue($tag['worker'] ?? RefreshWorker::class);
                if (!is_string($worker) || '' === $worker) {
                    throw new \LogicException(sprintf(
                        'Materialized view service "%s" must name its refresh worker.',
                        $serviceId,
                    ));
                }
                $definition = $this->requireService($container, $worker, RefreshWorker::class);
                $this->addModel($container, $models, $serviceId, $tag, new Definition(RefreshMaintenance::class, [
                    new Reference($worker),
                    new Reference($serviceId),
                ]));

                $identity = spl_object_id($definition);
                if (isset($owners[$identity])) {
                    throw new \LogicException(sprintf(
                        'Materialized view services "%s" and "%s" must have separate refresh workers.',
                        $owners[$identity],
                        $serviceId,
                    ));
                }
                $owners[$identity] = $serviceId;
            }
        }
    }

    /**
     * @param array<string, array{declaredId: string, service: string, priority: int, maintenance: Definition|Reference}> $models
     * @param array<array-key, mixed> $tag
     */
    private function addModel(
        ContainerBuilder $container,
        array &$models,
        string $serviceId,
        array $tag,
        Definition|Reference $maintenance,
    ): void {
        $declaredId = $tag['id'] ?? null;
        $id = is_string($declaredId) ? $container->getParameterBag()->resolveValue($declaredId) : null;
        // PHP converts canonical integer strings to integer array keys.
        if (!is_string($declaredId) || !is_string($id) || '' === $id || (string) (int) $id === $id) {
            throw new \LogicException(sprintf(
                'Read model maintenance service "%s" must declare a non-empty ID usable as a string key.',
                $serviceId,
            ));
        }
        if (isset($models[$id])) {
            throw new \LogicException(sprintf(
                'Read model maintenance ID "%s" is declared by both "%s" and "%s".',
                $id,
                $models[$id]['service'],
                $serviceId,
            ));
        }

        $priority = $container->getParameterBag()->resolveValue(($tag + ['priority' => 0])['priority']);
        if (!is_int($priority)) {
            throw new \LogicException(sprintf(
                'Read model maintenance service "%s" must declare its priority as an integer.',
                $serviceId,
            ));
        }
        $models[$id] = [
            'declaredId' => $declaredId,
            'service' => $serviceId,
            'priority' => $priority,
            'maintenance' => $maintenance,
        ];
    }

    /** @param class-string $type */
    private function requireService(ContainerBuilder $container, string $id, string $type): Definition
    {
        if (!$container->has($id)) {
            throw new \LogicException(sprintf('Read model maintenance requires service "%s" (%s).', $id, $type));
        }
        $definition = $container->findDefinition($id);
        // Symfony resolves inherited definitions after this pass.
        $classDefinition = $definition;
        $path = [$id];
        while ($classDefinition instanceof ChildDefinition && !isset($classDefinition->getChanges()['class'])) {
            $parent = $classDefinition->getParent();
            if (in_array($parent, $path, true)) {
                throw new ServiceCircularReferenceException($parent, [...$path, $parent]);
            }
            $path[] = $parent;
            $classDefinition = $container->findDefinition($parent);
        }

        $class = $container->getReflectionClass($classDefinition->getClass());
        if (null === $class || !is_a($class->getName(), $type, true)) {
            throw new \LogicException(sprintf('Service "%s" must be a %s.', $id, $type));
        }

        return $definition;
    }
}
