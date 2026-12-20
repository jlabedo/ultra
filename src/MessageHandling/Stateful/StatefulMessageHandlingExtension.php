<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\Events\EventRegistryInterface;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventStore\EventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContextPropagatorInterface;
use Ultra\MessageHandling\TagNames as MessageHandlingTagNames;
use Ultra\PersonalData\PersonalData;
use Ultra\Postgres\Session;
use Ultra\StateStore\StateDeclarations;
use Ultra\StateStore\StateMetadataRegistry;
use Ultra\StateStore\StateStore;

final class StatefulMessageHandlingExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        // Stateful bindings also compile in applications without a router compiler.
        $container->setParameter(MessageHandlingTagNames::MESSAGE_KINDS, []);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->has(Session::class)) {
                    $container->setDefinition(
                        SynchronizeSession::class,
                        new Definition(SynchronizeSession::class, [
                            new Reference(Session::class),
                        ])->addTag(MessageHandlingTagNames::ASPECT),
                    );
                }

                $eventSourced = null;
                if ($container->has(EventSourcedStateStore::class)) {
                    $eventSourced = new Definition(EventSourcedDecisionStates::class, [
                        new Reference(EventSourcedStateStore::class),
                        new Reference(EventStore::class),
                    ]);
                }

                $stored = null;
                $matcher = [];
                if ($container->has(StateStore::class)) {
                    $matcher = ['matcherConfig' => StateDeclarations::class];
                    $stored = new Reference(StoredStates::class);
                    $container->setDefinition(StoredStates::class, new Definition(StoredStates::class, [
                        new Reference(StateStore::class),
                        new Reference(StateMetadataRegistry::class),
                    ]));
                }

                $container->setDefinition(StateReaderAspect::class, new Definition(StateReaderAspect::class, [
                    $stored,
                    $eventSourced,
                ])->addTag(MessageHandlingTagNames::ASPECT, $matcher));

                $container->setDefinition(DecisionAspect::class, new Definition(DecisionAspect::class, [
                    $stored,
                    $eventSourced,
                    new Reference(EventRegistryInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(MessageContextPropagatorInterface::class),
                    new Reference(EventBusInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(EventStore::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(UltraNormalizer::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(MediatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(PersonalData::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    '%' . MessageHandlingTagNames::MESSAGE_KINDS . '%',
                ])->addTag(MessageHandlingTagNames::ASPECT, $matcher));
            }
        }, priority: 40);
    }
}
