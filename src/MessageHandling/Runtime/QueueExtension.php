<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\InMemory\InMemoryStorage;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Async\ScheduledMessageCanceller;
use Ultra\MessageHandling\Async\ScheduledQueueUnitOfWork;
use Ultra\MessageHandling\Command\DeadLetterCommand;
use Ultra\MessageHandling\Command\DrainQueueCommand;
use Ultra\Time\ClockInterface;
use Ultra\UnitOfWork\TagNames as UnitOfWorkTags;
use Ultra\UnitOfWork\UnitOfWork;

final class QueueExtension implements ContainerExtension, CompilerPassInterface
{
    public const string MESSAGE_TYPES = 'ultra.async.message_types';

    public function build(ContainerBuilder $container): void
    {
        if (class_exists(Command::class)) {
            $container
                ->register(DrainQueueCommand::class, DrainQueueCommand::class)
                ->setArguments([new Reference(QueueWorker::class)])
                ->addTag('console.command');
            foreach (DeadLetterCommand::DESCRIPTIONS as $name => $description) {
                $container
                    ->register($name, DeadLetterCommand::class)
                    ->setArgument(0, $name)
                    ->addTag('console.command', ['command' => $name, 'description' => $description]);
            }
        }

        // Collect execution handlers after the router compiler has registered them.
        $container->addCompilerPass($this, PassConfig::TYPE_BEFORE_OPTIMIZATION, -1);
    }

    public function process(ContainerBuilder $container): void
    {
        $this->ensureAsyncQueue($container);
        if (self::supportsCancellation($container, AsyncMessageSender::class)) {
            if ($container->hasDefinition(AsyncQueueUnitOfWork::class)) {
                $container->getDefinition(AsyncQueueUnitOfWork::class)->setClass(ScheduledQueueUnitOfWork::class);
            }
            if (!$container->has(ScheduledMessageCanceller::class)) {
                $container->setAlias(ScheduledMessageCanceller::class, AsyncMessageSender::class);
            }
        }

        $channels = self::indexedServices($container, TagNames::ASYNC_SENDER, 'channel');
        if ($container->hasDefinition(AsyncQueueUnitOfWork::class)) {
            $transports = [];
            foreach (array_unique($channels) as $id) {
                $transports[$id] = $this->bufferNamedSender($container, $id);
            }
            $channels = array_map(static fn(string $id) => $transports[$id], $channels);
        }
        $channels += ['default' => AsyncMessageSender::class];
        if (class_exists(Command::class)) {
            // Resolve the queue before the unit of work decorates the sender interface.
            if ($channels['default'] === AsyncMessageSender::class && $container->hasAlias(AsyncMessageSender::class)) {
                $channels['default'] = (string) $container->getAlias(AsyncMessageSender::class);
            }
            $queues = new ServiceLocatorArgument(array_map(static fn(string $id) => new Reference($id), $channels));
            foreach (DeadLetterCommand::DESCRIPTIONS as $name => $_) {
                $container->getDefinition($name)->setArgument(1, $queues);
            }
        }
        if (!$container->has(QueueWorker::class)) {
            $container
                ->register(QueueWorker::class, QueueWorker::class)
                ->setArguments([
                    new Reference(AsyncMessageReceiver::class),
                    new ServiceLocatorArgument(array_map(
                        static fn(string $id) => new Reference($id),
                        self::indexedServices($container, TagNames::ASYNC_HANDLER, 'route'),
                    )),
                    new Reference(UnitOfWork::class),
                    array_map(strval(...), array_keys($channels)),
                ])
                ->setPublic(true);
        }
    }

    /** Return the underlying transport ID for dead letter commands. */
    private function bufferNamedSender(ContainerBuilder $container, string $id): string
    {
        $buffer = self::bufferId($id);
        $class = self::supportsCancellation($container, $id)
            ? ScheduledQueueUnitOfWork::class
            : AsyncQueueUnitOfWork::class;
        $definition = $container->register($buffer, $class)->addTag(UnitOfWorkTags::UNIT_OF_WORK, [
            'priority' => -100,
        ]);

        // Synthetic transports are supplied after compilation and cannot be decorated.
        if ($container->getDefinition($id)->isSynthetic()) {
            $definition->setArguments([new Reference($id)]);
            return $id;
        }

        $inner = $buffer . '.inner';
        $definition->setDecoratedService($id)->setArguments([new Reference($inner)]);
        return $inner;
    }

    private static function supportsCancellation(ContainerBuilder $container, string $id): bool
    {
        $definition = $container->findDefinition($id);
        while ($definition instanceof ChildDefinition && null === $definition->getClass()) {
            $definition = $container->findDefinition($definition->getParent());
        }
        $class = $definition->getClass();

        return null !== $class && is_a($class, ScheduledMessageCanceller::class, true);
    }

    private function ensureAsyncQueue(ContainerBuilder $container): void
    {
        if ($container->has(AsyncMessageSender::class) && $container->has(AsyncMessageReceiver::class)) {
            return;
        }
        if (!$container->has(InMemoryQueue::class)) {
            $queue = $container->register(InMemoryQueue::class, InMemoryQueue::class);
            if ($container->has(ClockInterface::class)) {
                $queue->setArgument('$clock', new Reference(ClockInterface::class));
            }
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

    /**
     * @return array<string, string>
     */
    public static function senderChannels(ContainerBuilder $container): array
    {
        $channels = self::indexedServices($container, TagNames::ASYNC_SENDER, 'channel');
        if ($container->hasDefinition(AsyncQueueUnitOfWork::class)) {
            $channels = array_map(self::bufferId(...), $channels);
        }

        return $channels + ['default' => AsyncMessageSender::class];
    }

    private static function bufferId(string $id): string
    {
        return AsyncQueueUnitOfWork::class . '.' . $id;
    }

    /** @return array<string, string> */
    private static function indexedServices(ContainerBuilder $container, string $tagName, string $attribute): array
    {
        $services = [];
        foreach ($container->findTaggedServiceIds($tagName) as $serviceId => $tags) {
            foreach ($tags as $tag) {
                $key = $tag[$attribute] ?? null;
                if (!is_string($key) || '' === trim($key)) {
                    throw new \LogicException(sprintf(
                        'Service "%s" tagged "%s" must declare a non-empty "%s".',
                        $serviceId,
                        $tagName,
                        $attribute,
                    ));
                }

                if (isset($services[$key]) && $services[$key] !== $serviceId) {
                    throw new \LogicException(sprintf(
                        'Async %s "%s" is registered by both "%s" and "%s".',
                        $attribute,
                        $key,
                        $services[$key],
                        $serviceId,
                    ));
                }

                $services[$key] = $serviceId;
            }
        }

        return $services;
    }
}
