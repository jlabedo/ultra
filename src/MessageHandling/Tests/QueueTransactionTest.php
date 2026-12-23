<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\Async\AsyncReceiverUnitOfWork;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Async\ScheduledMessageCanceller;
use Ultra\MessageHandling\Async\ScheduledQueueUnitOfWork;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageHandlingExtension;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;
use Ultra\Messages\Attribute\Command;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\UltraLight;
use Ultra\Testing\UltraLightContainer;
use Ultra\Testing\UltraLightContainerFactoryInterface;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final readonly class MessageHandlingUnitOfWorkTestContainer extends UltraLightContainer
{
    public function mediator(): MediatorInterface
    {
        return $this->get('test.mediator');
    }

    public function queueWorker(): QueueWorker
    {
        return $this->get('test.queue_worker');
    }

    public function unitOfWork(): UnitOfWork
    {
        return $this->get('test.unit_of_work');
    }
}

final class NoopEventStore implements EventStore
{
    use \Ultra\EventStore\LoadsStreamsIndividually;

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        ?int $batchSize = null,
    ): LoadResult {
        return new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void {}
}

#[Command('alarm.named')]
final readonly class NamedAlarm
{
    public function __construct(
        public string $name,
    ) {}
}

#[Command]
final readonly class UnitOfWorkAsyncMessage {}

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_Compiler')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class QueueTransactionTest extends QueueTestCase
{
    public function test_enqueue_is_buffered_until_flush(): void
    {
        $inner = new InMemoryQueue();
        $queue = new AsyncQueueUnitOfWork($inner);

        $messageId = $queue->enqueue($this->envelope('first'));

        static::assertSame(1, $queue->pendingCount());
        static::assertSame(0, $inner->count());
        $queue->flush();

        static::assertFalse($queue->hasPendingChanges());
        $queue->flush();
        static::assertSame(1, $inner->count());
        $queue->enqueue($this->envelope('second'));
        $queue->flush();
        static::assertSame(2, $inner->count());

        $delivery = $inner->reserve();
        static::assertNotNull($delivery);
        static::assertSame($messageId->value, $delivery->messageId->value);
    }

    public function test_clear_drops_buffered_enqueues(): void
    {
        $inner = new InMemoryQueue();
        $queue = new AsyncQueueUnitOfWork($inner);

        $queue->enqueue($this->envelope('first'));
        $queue->clear();
        $queue->flush();

        static::assertSame(0, $queue->pendingCount());
        static::assertSame(0, $inner->count());
    }

    public function test_buffer_preserves_alarm_order_and_clear_drops_cancellation(): void
    {
        $f = $this->fixture();
        $buffer = new ScheduledQueueUnitOfWork($f->queue);
        $alarm = new AsyncEnqueueOptions(key: 'alarm');
        $f->queue->enqueue($this->envelope('existing'), $alarm);
        $buffer->cancel('alarm');
        static::assertTrue($buffer->hasPendingChanges());
        $buffer->clear();
        $buffer->flush();
        static::assertSame(1, $f->count());

        $buffer->enqueue($this->envelope('obsolete'), $alarm);
        $buffer->cancel('alarm');
        $id = $buffer->enqueue($this->envelope('latest'), $alarm);
        static::assertSame(3, $buffer->pendingCount());
        static::assertSame(1, $f->count());
        $buffer->flush();
        static::assertFalse($buffer->hasPendingChanges());
        static::assertSame(1, $f->count());
        static::assertSame($id->value, $f->queue->reserve()?->messageId->value);
    }

    #[DataProvider('transactionOutcomes')]
    public function test_buffered_cancel_participates_in_the_callers_transaction(bool $commit): void
    {
        $f = $this->fixture('postgres');
        $id = $f->queue->enqueue($this->envelope('existing'), new AsyncEnqueueOptions(key: 'alarm'));
        $buffer = new ScheduledQueueUnitOfWork($f->queue);
        $buffer->cancel('alarm');
        $f->connection->beginTransaction();
        $buffer->flush();
        static::assertSame(0, $f->count());
        if ($commit) {
            $f->connection->commit();
        } else {
            $f->connection->rollBack();
        }
        static::assertSame($commit ? null : $id->value, $f->queue->reserve()?->messageId->value);
    }

    public function test_failed_postgres_alarm_batch_restores_all_keys_and_keeps_the_outer_transaction_usable(): void
    {
        $f = $this->fixture('postgres');
        $buffer = new ScheduledQueueUnitOfWork($f->queue);
        $f->queue->enqueue($this->envelope('first'), new AsyncEnqueueOptions(key: 'a'));
        $f->queue->enqueue($this->envelope('second'), new AsyncEnqueueOptions(key: 'b'));
        $existing = $f->queue->enqueue($this->envelope('unrelated'));
        $buffer->cancel('b');
        $buffer->enqueue($this->envelope('replacement'), new AsyncEnqueueOptions(key: 'a', replace: true));
        $buffer->enqueue($this->envelope('duplicate'), new AsyncEnqueueOptions(messageId: $existing));
        $f->connection->beginTransaction();
        try {
            $buffer->flush();
            static::fail('The last insert must conflict with the unrelated message.');
        } catch (UniqueConstraintViolationException) {
            static::assertSame(3, $buffer->pendingCount());
            $buffer->clear();
            static::assertSame(3, $f->count());
            $f->connection->commit();
        }
        foreach (['first', 'second', 'unrelated'] as $value) {
            static::assertSame($value, $f->queue->reserve()?->envelope->message->value);
        }
    }

    public function test_acknowledge_is_buffered_until_flush(): void
    {
        $inner = new InMemoryQueue();
        $messageId = $inner->enqueue($this->envelope('first'));
        $receiver = new AsyncReceiverUnitOfWork($inner);

        $delivery = $receiver->reserve();
        static::assertNotNull($delivery);

        $receiver->acknowledge($delivery);

        static::assertTrue($receiver->hasPendingChanges());
        static::assertSame(1, $inner->count());

        $receiver->flush();

        static::assertFalse($receiver->hasPendingChanges());
        $receiver->flush();
        static::assertSame(0, $inner->count());
        $inner->enqueue($this->envelope('second'));
        $next = $receiver->reserve();
        static::assertNotNull($next);
        $receiver->acknowledge($next);
        $receiver->flush();
        static::assertFalse($receiver->hasPendingChanges());
        static::assertSame(0, $inner->count());
        static::assertSame($messageId->value, $delivery->messageId->value);
    }

    /** @return iterable<string, array{bool}> */
    public static function transactionOutcomes(): iterable
    {
        yield 'commit' => [true];
        yield 'rollback' => [false];
    }

    #[DataProvider('transactionOutcomes')]
    public function test_buffered_enqueues_participate_in_the_callers_transaction(bool $commit): void
    {
        $f = $this->fixture('postgres');
        $other = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        try {
            $peer = $f->peer($other);
            $buffer = new ScheduledQueueUnitOfWork($f->queue);
            $id = $buffer->enqueue($this->envelope('outbox'));
            $f->connection->beginTransaction();
            $buffer->flush();
            static::assertNull($peer->reserve());
            if ($commit)
                $f->connection->commit();
            else
                $f->connection->rollBack();
            $delivery = $peer->reserve();
            if ($commit) {
                static::assertNotNull($delivery);
                static::assertSame($id->value, $delivery->messageId->value);
            } else {
                static::assertNull($delivery);
            }
        } finally {
            $other->close();
        }
    }

    public function test_named_dispatch_and_cancellation_share_the_flush_and_rollback_boundary(): void
    {
        $f = $this->fixture('postgres');
        $app = $this
            ->ultraLight()
            ->withBundle(new PostgresQueueStorage(tablePrefix: $f->tablePrefix), new class implements
                ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container
                        ->setAlias('test.raw', (string) PostgresQueueStorage::rawSender($container, 'emails'))
                        ->setPublic(true);
                    $container
                        ->setAlias('test.emails', (string) PostgresQueueStorage::sender($container, 'emails'))
                        ->setPublic(true);
                }
            })
            ->withService($f->connection, 'database_connection')
            ->withService(new DbalTransactionManager($f->connection), TransactionManager::class)
            ->withService(new UltraNormalizer())
            ->withService(new class {
                #[Handles]
                #[Asynchronous('alarm.email', channel: 'emails')]
                public function handle(NamedAlarm $message): void {}
            })
            ->boot();
        $unit = $app->unitOfWork();
        $sender = $app->get('test.emails');
        static::assertInstanceOf(ScheduledMessageCanceller::class, $sender);
        $schedule = AsyncDispatch::scheduledAt($f->clock->instant(), key: 'alarm', replace: true)->asContext();
        $send = static fn() => $app->mediator()->send(new NamedAlarm('alarm'), $schedule);

        $send();
        static::assertSame(0, $f->count());
        $unit->flush();
        static::assertSame(1, $f->count());
        try {
            $unit->run(static function () use ($sender): void {
                $sender->cancel('alarm');
                throw new \RuntimeException('aborted');
            });
            static::fail('The failed handler must abort the unit of work.');
        } catch (\RuntimeException $error) {
            static::assertSame('aborted', $error->getMessage());
        }
        static::assertSame(1, $f->count());
        $other = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        try {
            $f->connection->beginTransaction();
            $app->get('test.raw')->cancel('alarm');
            static::assertSame(0, $f->count());
            static::assertFalse($unit->hasPendingChanges());
            $f->connection->rollBack();
            static::assertSame(1, $f->count());
            $f->connection->beginTransaction();
            $unit->run(static fn() => $sender->cancel('alarm'));
            static::assertSame(0, $f->count());
            static::assertSame(1, (int) $other->fetchOne('SELECT count(*) FROM ' . $f->tablePrefix . 'messages'));
            $f->connection->rollBack();
            static::assertSame(1, $f->count());
            $unit->run(static function () use ($send, $sender): void {
                $send();
                $sender->cancel('alarm');
            });
            static::assertSame(0, $f->count());
            $unit->run(static function () use ($send, $sender): void {
                $sender->cancel('alarm');
                $send();
            });
            static::assertSame(1, $app->queueWorker()->drain('emails'));
        } finally {
            $other->close();
        }
    }

    public function test_async_messages_are_only_visible_after_unit_of_work_flush(): void
    {
        $executed = false;

        $container = $this
            ->ultraLight()
            ->withAlias('test.queue', InMemoryQueue::class)
            ->withClass(NoopEventStore::class)
            ->withAlias(EventStore::class, NoopEventStore::class)
            ->withService(new class($executed) {
                public bool $executed;

                public function __construct(bool &$executed)
                {
                    $this->executed = &$executed;
                }

                #[Handles]
                #[Asynchronous('work.handle')]
                public function handle(UnitOfWorkAsyncMessage $message): void
                {
                    $this->executed = true;
                }
            })
            ->boot();

        $container->mediator()->send(new UnitOfWorkAsyncMessage());

        static::assertFalse($executed);
        static::assertSame(0, $container->queueWorker()->drain());

        $container->unitOfWork()->flush();

        static::assertSame(1, $container->queueWorker()->drain());
        static::assertTrue($executed);
        static::assertSame(0, $container->get('test.queue')->count());
        static::assertFalse($container->unitOfWork()->hasPendingChanges());
    }

    /**
     * @return UltraLight<MessageHandlingUnitOfWorkTestContainer>
     */
    private function ultraLight(): UltraLight
    {
        /** @var UltraLightContainerFactoryInterface<MessageHandlingUnitOfWorkTestContainer> $containerFactory */
        $containerFactory = new class implements UltraLightContainerFactoryInterface {
            public function create(Container $container): MessageHandlingUnitOfWorkTestContainer
            {
                return new MessageHandlingUnitOfWorkTestContainer($container);
            }
        };

        return new UltraLight()
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_uow_tests')
            ->withContainerFactory($containerFactory)
            ->withBundle(new UnitOfWorkExtension(), new MessageHandlingExtension(), new QueueExtension())
            ->withAlias('test.mediator', MediatorInterface::class)
            ->withAlias('test.queue_worker', QueueWorker::class)
            ->withAlias('test.unit_of_work', UnitOfWork::class);
    }
}
