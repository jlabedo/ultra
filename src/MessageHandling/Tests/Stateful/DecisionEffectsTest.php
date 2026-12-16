<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Events\EventsExtension;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\RecordingEventStore;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\Exception\NoHandlerFound;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\MessageContextKeys;
use Ultra\MessageHandling\MessageMetadata;
use Ultra\MessageHandling\ProceedResult;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\DecisionMode;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipOrder;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\StateStore\StateStore;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class DecisionEffectsTest extends DecisionTestCase
{
    public function test_only_send_dispatches_a_command_without_stores_and_preserves_the_decision_result(): void
    {
        $handler = new class {
            public array $commands = [];

            #[Handles]
            public function ship(ShipOrder $command): string
            {
                $this->commands[] = $command;
                return 'shipped';
            }
        };
        $mediator = $this
            ->application([InspectDecisionWithoutState::class])
            ->withService($handler)
            ->boot()
            ->get('test.mediator');

        $command = new ShipOrder('order');
        $send = new Send($command);
        $decision = new InspectDecisionWithoutState($send);
        static::assertSame($command, $mediator->send(new InspectDecisionWithoutState($command)));
        static::assertSame([], $mediator->send($decision, [DecisionMode::CONTEXT_KEY => DecisionMode::CHECK]));
        static::assertSame([], $handler->commands);
        static::assertSame($send, $mediator->send($decision));
        static::assertSame([$command], $handler->commands);
    }

    public function test_commands_receive_distinct_child_contexts_from_the_final_decision_context(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-03-04T05:06:07.123456Z'));
        $handler = new class {
            public array $contexts = [];

            #[Around(priority: 10)]
            public function enrich(callable $proceed, object $message, MessageContext $context): ProceedResult
            {
                $result = $proceed();
                return $message instanceof InspectDecisionWithoutState
                    ? $result->withContext($result->context->with('tenant', 'acme'))
                    : $result;
            }

            #[Handles]
            public function ship(ShipOrder $command, MessageContext $context): void
            {
                $this->contexts[] = $context;
            }
        };
        $mediator = $this
            ->application([InspectDecisionWithoutState::class])
            ->withService($clock, ClockInterface::class)
            ->withService($handler)
            ->boot()
            ->get('test.mediator');

        $local = new \stdClass();
        $custom = new Send(new ShipOrder('custom'), context: [
            'tenant' => 'other',
            '.service' => $local,
            MessageContextKeys::MESSAGE_ID => 'supplied',
            MessageContextKeys::CAUSATION_ID => 'supplied',
        ]);
        $send = new Send(new ShipOrder('order'));
        $mediator->send(new InspectDecisionWithoutState([$custom, $send, $send]), [
            MessageContextKeys::MESSAGE_ID => 'parent',
            MessageContextKeys::CORRELATION_ID => 'trace',
            MessageContextKeys::OCCURRED_AT => '2025-01-02T03:04:05.000001+02:00',
            '.local' => new \stdClass(),
        ]);
        static::assertCount(3, $handler->contexts);
        static::assertSame('other', $handler->contexts[0]->get('tenant'));
        static::assertSame($local, $handler->contexts[0]->local('service'));
        static::assertSame('acme', $handler->contexts[1]->get('tenant'));
        static::assertNull($handler->contexts[1]->local('service'));
        $ids = [];
        foreach ($handler->contexts as $context) {
            $metadata = new MessageMetadata($context);
            static::assertNotSame('parent', $metadata->messageId());
            static::assertNotSame('supplied', $metadata->messageId());
            $ids[] = $metadata->messageId();
            static::assertSame('parent', $metadata->causationId());
            static::assertSame('trace', $metadata->correlationId());
            static::assertEquals($clock->now(), $metadata->occurredAt());
            static::assertFalse($context->has('.local'));
        }
        static::assertCount(3, array_unique($ids));
    }

    public function test_a_dispatch_context_delays_only_its_command_from_enqueue_and_preserves_child_metadata(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-03-04T05:06:07Z'));
        $handler = new class {
            public array $deliveries = [];

            #[Handles]
            #[Asynchronous]
            public function ship(ShipOrder $command, MessageContext $context): void
            {
                $this->deliveries[$command->orderId] = $context;
            }
        };
        $container = $this
            ->application([InspectDecisionWithoutState::class])
            ->withBundle(new UnitOfWorkExtension(), new QueueExtension())
            ->withService($clock, ClockInterface::class)
            ->withClass(InMemoryQueue::class)
            ->withService($handler)
            ->withAlias('test.queue', InMemoryQueue::class)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
        $mediator = $container->get('test.mediator');
        $worker = $container->get(QueueWorker::class);
        $effects = [
            new Send(
                new ShipOrder('later'),
                AsyncDispatch::delayedBy(Duration::seconds(10))->asContext()->with('locale', 'fr'),
            ),
            new Send(new ShipOrder('now')),
            new Send(new ShipOrder('zero'), AsyncDispatch::delayedBy(Duration::zero())->asContext()),
        ];
        $decision = new InspectDecisionWithoutState($effects);
        static::assertSame([], $mediator->send($decision, [DecisionMode::CONTEXT_KEY => DecisionMode::CHECK]));
        static::assertSame(0, $container->get('test.queue')->count());

        $container->get('test.work')->run(function () use ($mediator, $decision, $effects, $clock): void {
            static::assertSame($effects, $mediator->send($decision, [
                MessageContextKeys::MESSAGE_ID => 'parent',
                MessageContextKeys::CORRELATION_ID => 'trace',
            ]));
            $clock->sleep(Duration::seconds(5));
        });
        static::assertSame(2, $worker->drain());
        static::assertSame(['now', 'zero'], array_keys($handler->deliveries));
        static::assertFalse($handler->deliveries['now']->has('locale'));
        $clock->sleep(Duration::seconds(9));
        static::assertFalse($worker->processOne());
        $clock->sleep(Duration::seconds(1));
        static::assertSame(1, $worker->drain());
        $context = $handler->deliveries['later'];
        static::assertSame('fr', $context->get('locale'));
        static::assertNull(AsyncDispatch::fromContext($context));
        $metadata = new MessageMetadata($context);
        static::assertSame('parent', $metadata->causationId());
        static::assertSame('trace', $metadata->correlationId());
        static::assertEquals(new \DateTimeImmutable('2026-03-04T05:06:07Z'), $metadata->occurredAt());
    }

    public function test_send_validates_array_context_like_the_mediator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Use a local key');
        new Send(new ShipOrder('order'), ['service' => new \stdClass()]);
    }

    public function test_a_schedule_in_the_send_context_does_not_defer_a_synchronous_handler(): void
    {
        $handler = new class {
            public ?AsyncDispatch $dispatch = null;

            #[Handles]
            public function ship(ShipOrder $command, MessageContext $context): void
            {
                $this->dispatch = AsyncDispatch::fromContext($context);
            }
        };
        $mediator = $this
            ->application([InspectDecisionWithoutState::class])
            ->withService($handler)
            ->boot()
            ->get('test.mediator');
        $schedule = AsyncDispatch::delayedBy(Duration::minutes(1));
        $mediator->send(new InspectDecisionWithoutState(new Send(new ShipOrder('order'), $schedule->asContext())));
        static::assertSame($schedule, $handler->dispatch);
    }

    public function test_a_child_decision_failure_discards_the_parent_and_earlier_child_writes(): void
    {
        $container = $this
            ->storedApplication(InspectDecisionWithoutState::class, CreateDecisionOrderCommand::class)
            ->withBundle(new UnitOfWorkExtension())
            ->withAlias(TransactionManager::class, InMemoryRowDatabase::class)
            ->boot();
        $decision = new InspectDecisionWithoutState([
            new DecisionOrderState('order', 'paid'),
            new Send(new CreateDecisionOrderCommand('other')),
            new Send(new CreateDecisionOrderCommand('order')),
        ]);

        try {
            $container->get('test.mediator')->send($decision);
            static::fail('The second child must see the order buffered by the parent.');
        } catch (\LogicException $failure) {
            static::assertSame('Order already exists.', $failure->getMessage());
        }
        $states = $container->get('test.state_store');
        static::assertNull($states->load(DecisionOrderState::class, 'order'));
        static::assertNull($states->load(DecisionOrderState::class, 'other'));
    }

    public function test_a_missing_command_handler_stops_later_dispatches(): void
    {
        $bus = new DecisionEventBus();
        $mediator = $this
            ->application([InspectDecisionWithoutState::class, DecisionNotification::class])
            ->withBundle(new EventsExtension())
            ->withService($bus, EventBusInterface::class)
            ->boot()
            ->get('test.mediator');

        try {
            $mediator->send(new InspectDecisionWithoutState([
                new Send(new ShipOrder('order')),
                new DecisionNotification('Order shipped'),
            ]));
            static::fail('An unroutable Send must fail the decision.');
        } catch (NoHandlerFound $failure) {
            static::assertStringContainsString(ShipOrder::class, $failure->getMessage());
            static::assertSame([], $bus->events);
        }
    }

    public function test_a_decision_buffers_all_states_and_appends_one_batch_before_dispatch_in_return_order(): void
    {
        $store = new RecordingEventStore(new InMemoryEventStore());
        $bus = new DecisionEventBus();
        $handler = new class($bus) {
            public array $observations = [];

            public function __construct(
                private DecisionEventBus $bus,
            ) {}

            #[Handles]
            public function ship(ShipOrder $command, StateStore $states, EventStore $events): void
            {
                $this->observations[] = [
                    $command,
                    $states->load(DecisionOrderState::class, $command->orderId),
                    count($events->load(StreamQuery::all())->events),
                    $this->bus->events,
                ];
            }
        };
        $container = $this
            ->storedApplication(InspectDecisionWithoutState::class)
            ->withBundle(new EventsExtension())
            ->withClass(CourseCreated::class, DecisionNotification::class, DecisionRecorded::class)
            ->withService($store, EventStore::class)
            ->withService($bus, EventBusInterface::class)
            ->withService($handler)
            ->boot();
        $state = new DecisionOrderState('order', 'paid');
        $notification = new DecisionNotification('Order paid');
        $event = new CourseCreated('course', 'Math', 12);
        $record = new DecisionRecorded('order');
        $first = new ShipOrder('order');
        $second = new ShipOrder('other');
        $other = new DecisionOrderState('other', 'paid');
        $effects = [new Send($first), $notification, $event, new Send($second), $record, $state, $other];
        $command = new InspectDecisionWithoutState($effects);
        $mediator = $container->get('test.mediator');

        static::assertSame([], $mediator->send($command, [DecisionMode::CONTEXT_KEY => DecisionMode::CHECK]));
        static::assertNull($container->get('test.state_store')->load(DecisionOrderState::class, 'order'));
        static::assertSame([], $store->appendCalls);
        static::assertSame([], $bus->events);
        static::assertSame([], $handler->observations);

        static::assertSame($effects, $mediator->send($command));
        static::assertEquals($state, $container->get('test.state_store')->load(DecisionOrderState::class, 'order'));
        static::assertCount(1, $store->appendCalls);
        static::assertSame([], $store->appendCalls[0]['appendConditions']);
        static::assertSame(
            ['course.created', 'decision.recorded'],
            array_map(
                static fn(\Ultra\EventStore\Event $event): string => $event->eventType,
                $store->load(StreamQuery::all())->events,
            ),
        );
        static::assertSame([$notification, $event, $record], $bus->events);
        static::assertEquals(
            [
                [$first, $state, 2, []],
                [$second, $other, 2, [$notification, $event]],
            ],
            $handler->observations,
        );
    }

    #[DataProvider('returnedEffects')]
    public function test_only_registered_returned_objects_become_effects_while_the_handler_result_is_preserved(
        string $family,
        string $shape,
    ): void {
        $container = $this->inspectedApplication($family)->boot();
        $event = new CourseCreated('course', 'Math', 12);
        $state = new DecisionOrderState('order', 'paid');
        $effect = 'stored' === $family ? $state : $event;
        $value = match ($shape) {
            'object' => $effect,
            'mixed list' => [
                null,
                42,
                new \stdClass(),
                $event,
                $state,
                new CourseCreated('other', 'History', 8),
                new DecisionOrderState('other', 'confirmed'),
            ],
            'null' => null,
            'scalar' => 'no effect',
            'unregistered' => new \stdClass(),
        };
        $command = match ($family) {
            'events' => new InspectDecisionCourse('course', $value),
            'stored' => new InspectDecisionOrder('order', $value),
            'mixed' => new InspectMixedDecision('course', 'order', $value),
        };
        static::assertSame($value, $container->get('test.mediator')->send($command));
        $hasEffect = in_array($shape, ['object', 'mixed list'], true);
        if ('stored' !== $family) {
            $events = $container->get(InMemoryEventStore::class)->load(StreamQuery::all())->events;
            static::assertCount($hasEffect ? ('mixed list' === $shape ? 2 : 1) : 0, $events);
            if ($hasEffect) {
                static::assertSame('course.created', $events[0]->eventType);
                static::assertSame(
                    ['courseId' => 'course', 'name' => 'Math', 'maxCapacity' => 12],
                    $events[0]->payload,
                );
            }
        }
        if ('events' !== $family) {
            static::assertEquals(
                $hasEffect ? $state : null,
                $container->get('test.state_store')->load(DecisionOrderState::class, 'order'),
            );
            static::assertEquals(
                'mixed list' === $shape ? new DecisionOrderState('other', 'confirmed') : null,
                $container->get('test.state_store')->load(DecisionOrderState::class, 'other'),
            );
        }
    }

    public static function returnedEffects(): iterable
    {
        foreach (['events', 'stored'] as $family) {
            foreach (['object', 'mixed list', 'null', 'scalar', 'unregistered'] as $shape) {
                yield $family . ' ' . $shape => [$family, $shape];
            }
        }
        yield 'both persistence families' => ['mixed', 'mixed list'];
    }
}
