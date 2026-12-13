<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\Async\AsyncReceiverUnitOfWork;
use Ultra\MessageHandling\TagNames as MessageTags;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionManagerDefaultsPass;

final class UnitOfWorkExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(UnitOfWorkParticipant::class)->addTag(TagNames::UNIT_OF_WORK);

        if (interface_exists(EventStore::class)) {
            $this->decorate($container, EventStore::class, EventStoreUnitOfWork::class, 10);
        }
        if (interface_exists(AsyncMessageSender::class)) {
            $this->decorate($container, AsyncMessageSender::class, AsyncQueueUnitOfWork::class, -100);
            $this->decorate($container, AsyncMessageReceiver::class, AsyncReceiverUnitOfWork::class, -90);
        }

        $container->addCompilerPass(new TransactionManagerDefaultsPass());
        $container
            ->register(UnitOfWork::class, UnitOfWork::class)
            ->setArguments([
                new TaggedIteratorArgument(TagNames::UNIT_OF_WORK),
                new Reference(TransactionManager::class),
            ]);

        if (class_exists(MessageTags::class)) {
            $container->getDefinition(UnitOfWork::class)->addTag(MessageTags::ASPECT);
        }
    }

    /** @param class-string<UnitOfWorkParticipant> $decorator */
    private function decorate(ContainerBuilder $container, string $service, string $decorator, int $priority): void
    {
        $container
            ->register($decorator)
            ->setDecoratedService($service, invalidBehavior: ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)
            ->setArguments([new Reference($decorator . '.inner')])
            ->addTag(TagNames::UNIT_OF_WORK, ['priority' => $priority]);
    }
}
