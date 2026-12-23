<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaderNames;
use Ultra\MessageHandling\Async\AsyncMessageId;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\ScheduledMessageCanceller;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\Command\DrainQueueCommand;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\EmptyMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\FarewellMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\GreetingMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\RecordedEvent;
use Ultra\MessageHandling_Compiler\Tests\Support\MessageHandlingCompilerTestCase;
use Ultra\Messages\Attribute\Command;
use Ultra\Time\Instant;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_Compiler')]
final class AsyncRoutingTest extends MessageHandlingCompilerTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function eventDeliveryModes(): iterable
    {
        yield 'mixed inline and queued' => [false];
        yield 'all queued' => [true];
    }

    #[DataProvider('eventDeliveryModes')]
    public function test_event_subscriptions_queue_their_own_routes_and_deliver_once_in_priority_order(bool $firstAsync): void
    {
        $log = new EventDeliveryLog();
        $container = $this
            ->ultraLight()
            ->withEventClass(RecordedEvent::class)
            ->withService($firstAsync ? new FirstQueuedListener($log) : new InlineListener($log))
            ->withService(new SecondQueuedListener($log))
            ->boot();
        $container->eventBus()->publish(new RecordedEvent('payload'));
        static::assertSame($firstAsync ? [] : ['first:payload'], $log->entries);
        static::assertSame($firstAsync ? 2 : 1, $container->asyncQueue()->count());
        static::assertSame($firstAsync ? 2 : 1, $container->queueWorker()->drain());
        static::assertSame(['first:payload', 'second:payload'], $log->entries);
        static::assertTrue($container->asyncQueue()->isEmpty());
        static::assertFalse($container->queueWorker()->processOne());
        static::assertSame(0, $container->queueWorker()->drain());
    }

    public function test_a_new_build_delivers_pending_events_to_the_renamed_subscription_only(): void
    {
        $producer = $this
            ->ultraLight()
            ->withEventClass(RecordedEvent::class)
            ->withService(new SecondQueuedListener(new EventDeliveryLog()))
            ->boot();
        $producer->eventBus()->publish(new RecordedEvent('pending'));

        $log = new EventDeliveryLog();
        $consumer = $this
            ->ultraLight()
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_compiler_tests/next')
            ->withService($producer->asyncQueue())
            ->withEventClass(RecordedEvent::class)
            ->withService(new FirstQueuedListener($log))
            ->withService(new class($log) {
                public function __construct(
                    private EventDeliveryLog $log,
                ) {}

                #[Handles]
                #[Asynchronous('events.second')]
                public function record(RecordedEvent $event): void
                {
                    $this->log->entries[] = 'renamed:' . $event->payload;
                }
            })
            ->boot();

        self::assertSame(1, $consumer->queueWorker()->drain());
        self::assertSame(['renamed:pending'], $log->entries);
    }

    public function test_self_handlers_with_identical_methods_enqueue_distinct_routes(): void
    {
        $first = new
            #[Command]
            class {
                #[Handles]
                #[Asynchronous('first.run')]
                public function run(): void {}
            };
        $second = new
            #[Command]
            class {
                #[Handles]
                #[Asynchronous('second.run')]
                public function run(): void {}
            };
        $app = $this->ultraLight()->withClass($first::class, $second::class)->boot();
        $app->mediator()->send($first);
        $app->mediator()->send($second);

        $routes = [];
        foreach ($app->asyncQueue()->pendingEnvelopes() as $envelope) {
            $routes[] = $envelope->headers->getString(AsyncHeaderNames::ROUTE);
        }
        self::assertSame(['first.run', 'second.run'], $routes);
        self::assertSame(2, $app->queueWorker()->drain());
    }

    public function test_console_drains_the_default_queue_without_a_cache_or_postgres(): void
    {
        $log = new EventDeliveryLog();
        $container = $this
            ->ultraLight()
            ->withEventClass(RecordedEvent::class)
            ->withService(new SecondQueuedListener($log))
            ->withAlias('test.drain', DrainQueueCommand::class)
            ->boot();
        $container->eventBus()->publish(new RecordedEvent('payload'));
        $command = $container->get('test.drain');
        self::assertInstanceOf(DrainQueueCommand::class, $command);
        $tester = new CommandTester($command);
        try {
            $tester->execute(['queue' => ['default', 'unknown']]);
            self::fail('An unknown queue must be rejected before reserving a delivery.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Unknown queue "unknown".', $exception->getMessage());
        }
        self::assertSame([], $log->entries);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(['second:payload'], $log->entries);
    }

    public function test_console_time_limit_finishes_the_current_delivery_and_leaves_the_next_queued(): void
    {
        $handler = new class {
            public int $calls = 0;

            #[Handles]
            #[Asynchronous('empty.handle')]
            public function handle(EmptyMessage $message): void
            {
                if (1 === ++$this->calls) {
                    usleep(100_000);
                }
            }
        };
        $container = $this
            ->ultraLight()
            ->withService($handler)
            ->withAlias('test.drain', DrainQueueCommand::class)
            ->boot();
        $container->mediator()->send(new EmptyMessage());
        $container->mediator()->send(new EmptyMessage());
        $tester = new CommandTester($container->get('test.drain'));
        foreach (['bad', '-1', '-0.0000001', '1e20', '1e999'] as $limit) {
            try {
                $tester->execute(['--time-limit' => $limit]);
                self::fail('An invalid time limit must be rejected before reservation.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('time limit', $exception->getMessage());
            }
        }
        $tester->execute(['--time-limit' => '0']);
        self::assertSame(0, $handler->calls);
        $tester->execute(['--time-limit' => '0.05', 'queue' => ['default']]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(1, $handler->calls);
        self::assertSame(1, $container->asyncQueue()->count());
        $tester->execute([]);
        self::assertSame(2, $handler->calls);
    }

    public function test_sync_and_async_handlers_on_different_messages(): void
    {
        $syncExecuted = false;

        $container = $this
            ->ultraLight()
            ->withService(new class($syncExecuted) {
                public bool $syncExecuted;

                public function __construct(bool &$syncExecuted)
                {
                    $this->syncExecuted = &$syncExecuted;
                }

                #[Handles]
                public function greet(GreetingMessage $message): string
                {
                    $this->syncExecuted = true;

                    return 'Hello, ' . $message->name . '!';
                }

                #[Handles]
                #[Asynchronous('greeting.farewell')]
                public function farewell(FarewellMessage $message): string
                {
                    return 'Goodbye, ' . $message->name . '!';
                }
            })
            ->boot();

        // Sync handler returns result immediately
        $syncResult = $container->mediator()->send(new GreetingMessage('Alice'));
        static::assertSame('Hello, Alice!', $syncResult);
        static::assertTrue($syncExecuted);
        static::assertSame(0, $container->asyncQueue()->count());

        // Async handler returns null and enqueues
        $asyncResult = $container->mediator()->send(new FarewellMessage('Bob'));
        static::assertNull($asyncResult);
        static::assertSame(1, $container->asyncQueue()->count());
    }

    public function test_async_dispatch_context_can_schedule_async_handler(): void
    {
        $executed = false;

        $container = $this
            ->ultraLight()
            ->withService(new class($executed) {
                public bool $executed;

                public function __construct(bool &$executed)
                {
                    $this->executed = &$executed;
                }

                #[Handles]
                #[Asynchronous('empty.handle')]
                public function handle(EmptyMessage $message): void
                {
                    $this->executed = true;
                }
            })
            ->boot();

        $container->mediator()->send(
            new EmptyMessage(),
            AsyncDispatch::scheduledAt(
                Instant::parse('3000-01-01T00:00:00Z'),
                key: 'alarm',
                replace: true,
            )->asContext(),
        );

        static::assertSame(1, $container->asyncQueue()->count());
        static::assertSame(0, $container->queueWorker()->drain());
        static::assertFalse($executed);

        $container->mediator()->send(
            new EmptyMessage(),
            AsyncDispatch::scheduledAt(
                Instant::parse('2000-01-01T00:00:00Z'),
                key: 'alarm',
                replace: true,
            )->asContext(),
        );
        static::assertSame(1, $container->asyncQueue()->count());
        $container->asyncQueue()->cancel('alarm');
        static::assertSame(0, $container->asyncQueue()->count());
        static::assertSame(0, $container->queueWorker()->drain());
        static::assertFalse($executed);
    }

    public function test_a_buffered_send_only_transport_does_not_advertise_cancellation(): void
    {
        $builder = new ContainerBuilder();
        new UnitOfWorkExtension()->build($builder);
        new QueueExtension()->build($builder);
        $builder->register(RecordingAsyncSender::class)->setPublic(true);
        $builder->setAlias(AsyncMessageSender::class, RecordingAsyncSender::class)->setPublic(true);
        $builder->getDefinition(UnitOfWork::class)->setPublic(true);
        $builder->compile();

        $sender = $builder->get(AsyncMessageSender::class);
        self::assertNotInstanceOf(ScheduledMessageCanceller::class, $sender);
        $raw = $builder->get(RecordingAsyncSender::class);
        $envelope = new AsyncEnvelope(new EmptyMessage(), MessageContext::empty());
        $sender->enqueue($envelope);
        self::assertSame([], $raw->envelopes);
        $builder->get(UnitOfWork::class)->flush();
        self::assertSame([$envelope], $raw->envelopes);
    }

    public function test_async_handlers_are_routed_to_their_named_sender_channel(): void
    {
        $sender = new RecordingAsyncSender();
        $executed = false;

        $container = $this
            ->ultraLight()
            ->withService($sender, 'test.email_sender')
            ->withBundle(new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container->getDefinition('test.email_sender')->addTag(TagNames::ASYNC_SENDER, [
                        'channel' => 'emails',
                    ]);
                }
            })
            ->withService(new class($executed) {
                public bool $executed;

                public function __construct(bool &$executed)
                {
                    $this->executed = &$executed;
                }

                #[Handles]
                #[Asynchronous('greeting.email', channel: 'emails')]
                public function handle(GreetingMessage $message): void
                {
                    $this->executed = true;
                }
            })
            ->boot();

        $schedule = AsyncDispatch::scheduledAt(Instant::parse('3000-01-01T00:00:00Z'));
        $container->mediator()->send(
            new GreetingMessage('Alice'),
            $schedule
                ->asContext()
                ->withLocal('runtime', new \stdClass())
                ->with('tenant', 'alpha'),
        );

        static::assertFalse($executed);
        static::assertCount(1, $sender->envelopes);
        self::assertSame('greeting.email', $sender->envelopes[0]->headers->getString(AsyncHeaderNames::ROUTE));
        static::assertInstanceOf(GreetingMessage::class, $sender->envelopes[0]->message);
        static::assertSame($schedule->availableAt, $sender->options?->availableAt);
        $context = $sender->envelopes[0]->messageContext;
        static::assertSame('alpha', $context->get('tenant'));
        static::assertNull($context->local('runtime'));
        static::assertNull(AsyncDispatch::fromContext($context));
    }
}

final class EventDeliveryLog
{
    /** @var list<string> */
    public array $entries = [];
}

final readonly class InlineListener
{
    public function __construct(
        private EventDeliveryLog $log,
    ) {}

    #[Handles(priority: 20)]
    public function handle(RecordedEvent $event): void
    {
        $this->log->entries[] = 'first:' . $event->payload;
    }
}

final readonly class FirstQueuedListener
{
    public function __construct(
        private EventDeliveryLog $log,
    ) {}

    #[Handles(priority: 20)]
    #[Asynchronous('events.first')]
    public function handle(RecordedEvent $event): void
    {
        $this->log->entries[] = 'first:' . $event->payload;
    }
}

final readonly class SecondQueuedListener
{
    public function __construct(
        private EventDeliveryLog $log,
    ) {}

    #[Handles(priority: 10)]
    #[Asynchronous('events.second')]
    public function handle(RecordedEvent $event): void
    {
        $this->log->entries[] = 'second:' . $event->payload;
    }
}

final class RecordingAsyncSender implements AsyncMessageSender
{
    /** @var list<AsyncEnvelope> */
    public array $envelopes = [];
    public ?AsyncEnqueueOptions $options = null;

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $this->envelopes[] = $envelope;
        $this->options = $options;

        return $options->messageId ?? AsyncMessageId::generate();
    }
}
