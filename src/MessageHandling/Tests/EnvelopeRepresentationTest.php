<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Dbal\Connection;
use Ultra\Events\Attribute\Event;
use Ultra\Events\EventRegistryInterface;
use Ultra\Events\EventsExtension;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaderNames;
use Ultra\MessageHandling\Async\AsyncHeaders;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\MessageHandlingExtension;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\Tests\Support\QueueFixture;
use Ultra\MessageHandling\Tests\Support\QueueMessage;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\MessageTypeMap;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\UltraLight;
use Ultra\Testing\UltraLightContainer;
use Ultra\UnitOfWork\UnitOfWork;

#[CoversNamespace('Ultra\\Messages')]
#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class EnvelopeRepresentationTest extends QueueTestCase
{
    public function test_a_new_build_reads_a_command_after_both_message_and_handler_were_renamed(): void
    {
        $f = $this->fixture('postgres');
        $app = $this->application($f);
        $producer = $app->withService(new class {
            #[Handles]
            #[Asynchronous('orders.ship')]
            public function handle(OriginalCommand $command): void {}
        })->boot();
        $producer->get(MediatorInterface::class)->send(new OriginalCommand('pending'));

        $handler = new class {
            public ?RenamedCommand $received = null;

            #[Handles]
            #[Asynchronous('orders.ship')]
            public function ship(RenamedCommand $command): void
            {
                $this->received = $command;
            }
        };
        $consumer = $app
            ->withBuildDir(dirname(__DIR__, 3) . '/var/renamed_messages')
            ->withService($handler)
            ->boot();
        self::assertSame(1, $consumer->get(QueueWorker::class)->drain());
        self::assertEquals(new RenamedCommand('pending'), $handler->received);
        self::assertSame(0, $f->count());
    }

    public function test_event_subscriptions_use_the_concrete_event_name_and_commands_stay_out_of_the_event_registry(): void
    {
        $f = $this->fixture('postgres');
        $handler = new class {
            public ?ShipmentEvent $received = null;

            #[Handles]
            #[Asynchronous('orders.notify')]
            public function notify(ShipmentEvent $event): void
            {
                $this->received = $event;
            }

            #[Handles]
            #[Asynchronous('orders.ship')]
            public function ship(OriginalCommand $command): void {}
        };
        $app = $this
            ->application($f)
            ->withBundle(new EventsExtension())
            ->withClass(OrderShipped::class)
            ->withService($handler)
            ->withAlias('events', EventRegistryInterface::class)
            ->boot();
        self::assertSame(['orders.shipped' => OrderShipped::class], $app->get('events')->all());
        $app->get(EventBusInterface::class)->publish(new OrderShipped('42'));
        self::assertSame(
            'orders.shipped',
            $f->connection->fetchOne("SELECT headers->>'ultra.message.type' FROM " . $f->tablePrefix . 'messages'),
        );
        self::assertSame(1, $app->get(QueueWorker::class)->drain());
        self::assertEquals(new OrderShipped('42'), $handler->received);
    }

    public function test_the_codec_rejects_an_unregistered_class_before_encoding(): void
    {
        $codec = new MapperAsyncEnvelopeCodec(new UltraNormalizer(), new MessageTypeMap([]));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(QueueMessage::class);
        $codec->encode($this->envelope('unknown'));
    }

    public function test_a_php_class_in_the_type_header_cannot_bypass_the_map(): void
    {
        $codec = new MapperAsyncEnvelopeCodec(
            new UltraNormalizer(),
            new MessageTypeMap(['test.message' => QueueMessage::class]),
        );
        $headers = AsyncHeaders::empty()->with(AsyncHeaderNames::MESSAGE_TYPE, QueueMessage::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown async message type');
        $codec->decode('{"value":"unknown"}', $headers, []);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function contexts(): iterable
    {
        yield 'empty propagated context' => [[]];
        yield 'populated propagated context' => [['traceId' => 'trace-1']];
    }

    #[DataProvider('contexts')]
    public function test_persistent_delivery_round_trips_the_body_headers_and_propagated_context(array $attributes): void
    {
        $f = $this->fixture('postgres');
        $envelope = $this->envelope('hello');
        $f->queue->enqueue(
            new AsyncEnvelope(
                $envelope->message,
                MessageContext::fromArray($attributes)->withLocal('runtime', new \stdClass()),
                $envelope->headers,
            ),
        );
        $row = $f->connection->fetchAssociative(
            "SELECT convert_from(body, 'UTF8') AS body, headers, attributes FROM " . $f->tablePrefix . 'messages',
        );
        static::assertIsArray($row);
        static::assertSame('{"value":"hello"}', $row['body']);
        static::assertStringContainsString('test.route', $row['headers']);
        static::assertSame($attributes, json_decode($row['attributes'], true, flags: JSON_THROW_ON_ERROR));

        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        static::assertInstanceOf(QueueMessage::class, $delivery->envelope->message);
        static::assertSame('hello', $delivery->envelope->message->value);
        static::assertSame($attributes, $delivery->envelope->messageContext->all());
        static::assertFalse($delivery->envelope->messageContext->has('.runtime'));
        static::assertSame('test.route', $delivery->envelope->headers->getString(AsyncHeaderNames::ROUTE));
        static::assertSame('application/json', $delivery->envelope->headers->getString(AsyncHeaderNames::CONTENT_TYPE));
        static::assertSame('test.message', $delivery->envelope->headers->getString(AsyncHeaderNames::MESSAGE_TYPE));
        $f->queue->acknowledge($delivery);
        static::assertSame(0, $f->count());
    }

    /** @return UltraLight<UltraLightContainer> */
    private function application(QueueFixture $f): UltraLight
    {
        return new UltraLight()
            ->withBundle(
                new MessageHandlingExtension(),
                new QueueExtension(),
                new PostgresQueueStorage(tablePrefix: $f->tablePrefix),
            )
            ->withService(PostgresTestSupport::sql($f->connection), Connection::class)
            ->withService(new UltraNormalizer())
            ->withService(new UnitOfWork([]));
    }
}

#[Command('orders.ship-command')]
final readonly class OriginalCommand
{
    public function __construct(
        public string $id,
    ) {}
}

#[Command('orders.ship-command')]
final readonly class RenamedCommand
{
    public function __construct(
        public string $id,
    ) {}
}

interface ShipmentEvent {}

#[Event('orders.shipped')]
final readonly class OrderShipped implements ShipmentEvent
{
    public function __construct(
        public string $id,
    ) {}
}
