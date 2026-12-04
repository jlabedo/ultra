<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\InMemory\InMemoryStorage;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\Async\AsyncReceiverUnitOfWork;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Command\DrainQueueCommand;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkRunner;

final class QueueExtension implements ContainerExtension, CompilerPassInterface
{
    public function build(ContainerBuilder $container): void
    {
        if (class_exists(Command::class)) {
            $container
                ->register(DrainQueueCommand::class, DrainQueueCommand::class)
                ->setArguments([new Reference(QueueWorker::class)])
                ->addTag('console.command');
        }

        $container->addCompilerPass($this, PassConfig::TYPE_BEFORE_OPTIMIZATION, 25);
    }

    public function process(ContainerBuilder $container): void
    {
        $this->ensureAsyncQueue($container);
        $this->ensureAsyncQueueUnitOfWork($container);
        if (!$container->has(QueueWorker::class)) {
            $container
                ->register(QueueWorker::class, QueueWorker::class)
                ->setArguments([
                    new Reference(AsyncMessageReceiver::class),
                    new Reference('service_container'),
                    new Reference(UnitOfWorkRunner::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    array_map(strval(...), array_keys(self::senderChannels($container))),
                ])
                ->setPublic(true);
        }
    }

    private function ensureAsyncQueue(ContainerBuilder $container): void
    {
        if ($container->has(AsyncMessageSender::class) && $container->has(AsyncMessageReceiver::class)) {
            return;
        }
        if (!$container->has(InMemoryQueue::class)) {
            $queue = $container->register(InMemoryQueue::class, InMemoryQueue::class);
            if (class_exists(InMemoryStorage::class)) {
                if (!$container->has(InMemoryStorage::class)) {
                    $container->register(InMemoryStorage::class, InMemoryStorage::class);
                }
                $queue->setArgument('$storage', new Reference(InMemoryStorage::class));
            }
        }

        if (!$container->has(AsyncMessageSender::class)) {
            $container->setAlias(AsyncMessageSender::class, InMemoryQueue::class);
        }

        if (!$container->has(AsyncMessageReceiver::class)) {
            $container->setAlias(AsyncMessageReceiver::class, InMemoryQueue::class);
        }
    }

    private function ensureAsyncQueueUnitOfWork(ContainerBuilder $container): void
    {
        if (!$container->has(UnitOfWork::class) || $container->hasDefinition(AsyncQueueUnitOfWork::class)) {
            return;
        }

        $definition = new Definition(AsyncQueueUnitOfWork::class, [
            new Reference(AsyncQueueUnitOfWork::class . '.inner'),
        ]);
        $definition
            ->setDecoratedService(AsyncMessageSender::class)
            ->addTag(TagNames::ASYNC_SENDER, ['channel' => 'default'])
            ->addTag('ultra_unit_of_work.unit_of_work', ['priority' => -100]);

        $container->setDefinition(AsyncQueueUnitOfWork::class, $definition);

        if (!$container->hasDefinition(AsyncReceiverUnitOfWork::class)) {
            $receiverDefinition = new Definition(AsyncReceiverUnitOfWork::class, [
                new Reference(AsyncReceiverUnitOfWork::class . '.inner'),
            ]);
            $receiverDefinition->setDecoratedService(
                AsyncMessageReceiver::class,
            )->addTag('ultra_unit_of_work.unit_of_work', ['priority' => -90]);

            $container->setDefinition(AsyncReceiverUnitOfWork::class, $receiverDefinition);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function senderChannels(ContainerBuilder $container): array
    {
        $channels = [];

        foreach ($container->findTaggedServiceIds(TagNames::ASYNC_SENDER) as $serviceId => $tags) {
            foreach ($tags as $tag) {
                $channel = $tag['channel'] ?? null;
                if (!is_string($channel) || '' === $channel) {
                    throw new \LogicException(sprintf(
                        'Async sender service "%s" must declare a non-empty "channel" tag attribute.',
                        $serviceId,
                    ));
                }

                if (isset($channels[$channel]) && $channels[$channel] !== $serviceId) {
                    throw new \LogicException(sprintf(
                        'Async sender channel "%s" is registered by both "%s" and "%s".',
                        $channel,
                        $channels[$channel],
                        $serviceId,
                    ));
                }

                $channels[$channel] = $serviceId;
            }
        }

        $channels['default'] ??= AsyncMessageSender::class;

        return $channels;
    }
}
