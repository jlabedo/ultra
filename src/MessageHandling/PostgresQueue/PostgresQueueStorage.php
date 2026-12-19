<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_PostgresQueue;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\Dbal\Connection;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\TagNames;
use Ultra\Messages\MessageTypeMap;

final readonly class PostgresQueueStorage implements ContainerExtension
{
    public function __construct(
        private string $connection = Connection::class,
        private string $tablePrefix = PostgresAsyncQueue::DEFAULT_TABLE_PREFIX,
    ) {}

    public function build(ContainerBuilder $container): void
    {
        $container
            ->register(PostgresAsyncQueueSchema::class)
            ->setArguments([$this->tablePrefix])
            ->addTag('ultra.schema.fragment', ['method' => 'definition']);
        $container->register(QueueExtension::MESSAGE_TYPES, MessageTypeMap::class)->setArguments([[]]);
        $container
            ->register(MapperAsyncEnvelopeCodec::class)
            ->setArguments([
                new Reference(UltraNormalizer::class),
                new Reference(QueueExtension::MESSAGE_TYPES),
            ]);
        $container
            ->register(PostgresAsyncQueue::class)
            ->setArguments([
                new Reference($this->connection),
                new Reference(MapperAsyncEnvelopeCodec::class),
                'default',
                $this->tablePrefix,
            ]);
        $container->setAlias(AsyncMessageSender::class, PostgresAsyncQueue::class);
        $container->setAlias(AsyncMessageReceiver::class, PostgresAsyncQueue::class);
    }

    /** The raw sender participates directly in the producer's DBAL transaction. */
    public static function sender(ContainerBuilder $container, string $name): Reference
    {
        if ('default' === $name) {
            return new Reference(PostgresAsyncQueue::class);
        }
        $id = 'ultra.queue.postgres.' . $name;
        if (!$container->has($id)) {
            $container
                ->setDefinition($id, new ChildDefinition(PostgresAsyncQueue::class))
                ->replaceArgument(2, $name)
                ->addTag(TagNames::ASYNC_SENDER, ['channel' => $name]);
        }
        return new Reference($id);
    }
}
