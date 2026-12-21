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
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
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
use Ultra\Messages\Attribute\Query;
use Ultra\PersonalData\Erase;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Record;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData\SubjectErased;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Delete;
use Ultra\StatefulMessageHandling\DeleteIfPresent;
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
    public function test_a_single_delete_preserves_the_result_and_removes_the_order_at_flush(): void
    {
        $container = $this->inspectedApplication('stored')->boot();
        $order = new DecisionOrderState('order', 'paid');
        $states = $container->get('test.state_store');
        $states->save($order);
        $this->flush($container);

        $delete = new Delete($order);
        static::assertSame($delete, $container->get('test.mediator')->send(new InspectDecisionOrder('order', $delete)));
        $this->flush($container);
        static::assertNull($states->load(DecisionOrderState::class, 'order'));
    }

    public function test_delete_if_present_by_identity_can_be_repeated_without_injecting_the_order(): void
    {
        $container = $this->storedApplication(InspectDecisionWithoutState::class)->boot();
        $states = $container->get('test.state_store');
        $states->save(new DecisionOrderState('order', 'paid'));
        $this->flush($container);

        $delete = new DeleteIfPresent(DecisionOrderState::class, 'order');
        $command = new InspectDecisionWithoutState($delete);
        $mediator = $container->get('test.mediator');
        static::assertSame($delete, $mediator->send($command));
        static::assertNull($states->load(DecisionOrderState::class, 'order'));
        $this->flush($container);
        static::assertNull($states->load(DecisionOrderState::class, 'order'));
        $mediator->send($command);
        $this->flush($container);
    }

    public static function deletions(): iterable
    {
        yield 'strict' => [new Delete(new DecisionOrderState('order', 'paid'))];
        yield 'optional' => [new DeleteIfPresent(DecisionOrderState::class, 'order')];
    }

    #[DataProvider('deletions')]
    public function test_delete_requires_a_state_store_even_without_injected_states(Delete|DeleteIfPresent $effect): void
    {
        $mediator = $this->application([InspectDecisionWithoutState::class])->boot()->get('test.mediator');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('state store');
        $mediator->send(new InspectDecisionWithoutState($effect));
    }

    public function test_delete_rejects_an_unmapped_target(): void
    {
        $mediator = $this->storedApplication(InspectDecisionWithoutState::class)->boot()->get('test.mediator');
        $this->expectException(\Ultra\StateStore\Exception\UnknownStateException::class);
        $mediator->send(new InspectDecisionWithoutState(new Delete(new ShipOrder('order'))));
    }

    public function test_only_returned_personal_effects_are_applied_in_order_without_a_journal_or_state_store(): void
    {
        $storage = new InMemoryPersonalDataStorage();
        $data = new PersonalData($storage);
        $mediator = $this
            ->application([InspectDecisionWithoutState::class])
            ->withBundle(new UnitOfWorkExtension())
            ->withService($data)
            ->boot()
            ->get('test.mediator');

        $subject = new Subject('student', '1');
        $discarded = new Record($subject, 'identity', ['name' => 'Discarded']);
        $mediator->send(new InspectDecisionWithoutState([]));
        static::assertSame([], $storage->load([$discarded->reference->id]));

        $identity = new Record($subject, 'identity', ['name' => 'Ada']);
        $profile = new Record($subject, 'profile', ['name' => 'Author']);
        static::assertSame($profile, $mediator->send(new InspectDecisionWithoutState($profile)));
        $mediator->send(new InspectDecisionWithoutState([$identity, new Erase($subject, 'identity')]));
        static::assertSame(
            [null, ['name' => 'Author']],
            $data->resolveMany([$identity->reference, $profile->reference]),
        );

        try {
            $mediator->send(new InspectDecisionWithoutState([new Erase($subject), $discarded]));
            static::fail('Erasure must prevent a later record in the same decision.');
        } catch (SubjectErased) {
            static::assertSame(['name' => 'Author'], $data->resolve($profile->reference));
            static::assertSame([], $storage->load([$discarded->reference->id]));
        }
        $mediator->send(new InspectDecisionWithoutState(new Erase($subject)));
        static::assertNull($data->resolve($profile->reference));
    }

    public function test_a_record_shared_by_state_and_event_is_visible_to_earlier_sends_and_erased_in_both(): void
    {
        $memory = new InMemoryStorage();
        $database = new InMemoryRowDatabase();
        $data = new PersonalData(new InMemoryPersonalDataStorage($memory));
        $bus = new DecisionEventBus();
        $handler = new class {
            public array $seen = [];

            #[Handles]
            public function ship(ShipOrder $command, StateStore $states, PersonalData $data): void
            {
                $state = $states->load(DeliveryState::class, $command->orderId);
                $this->seen[] = $data->resolve($state->address);
            }
        };
        $container = $this
            ->application([InspectDecisionWithoutState::class, DeliveryState::class], database: $database)
            ->withBundle(new EventsExtension(), new UnitOfWorkExtension())
            ->withClass(DeliveryScheduled::class, InMemoryEventStore::class)
            ->withAlias(EventStore::class, InMemoryEventStore::class)
            ->withService(new InMemoryTransactionManager($memory, $database), TransactionManager::class)
            ->withService($bus, EventBusInterface::class)
            ->withService($memory)
            ->withService($data)
            ->withService($handler)
            ->boot();
        $mediator = $container->get('test.mediator');
        $events = $container->get(EventStore::class);
        $states = $container->get('test.state_store');
        $subject = new Subject('customer', '1');
        $address = new Record($subject, 'address', ['street' => 'New Street']);
        $event = new DeliveryScheduled('order', $address->reference);
        $state = new DeliveryState('order', $address->reference);
        $ship = new Send(new ShipOrder('order'));
        $effects = [$ship, $event, $state, $address];
        $result = $mediator->send(new InspectDecisionWithoutState($effects));

        static::assertSame($effects, $result);
        static::assertStringNotContainsString('New Street', serialize($result));
        static::assertSame([['street' => 'New Street']], $handler->seen);
        static::assertSame([$event], $bus->events);
        $history = $events->load(StreamQuery::all())->events;
        static::assertSame(['orderId' => 'order', 'address' => $address->reference->id], $history[0]->payload);
        static::assertSame(
            $address->reference->id,
            $database->row(DecisionSchema::DELIVERIES, 'order_id', 'order')['address'],
        );
        static::assertEquals($state, $states->load(DeliveryState::class, 'order'));
        static::assertFalse($data->hasPendingChanges());

        $mediator->send(new InspectDecisionWithoutState([$ship, new Erase($subject, 'address')]));
        static::assertSame([['street' => 'New Street'], null], $handler->seen);
        static::assertNull($data->resolve($event->address));
        static::assertNull($data->resolve($states->load(DeliveryState::class, 'order')->address));

        $late = new Record($subject, 'address', ['street' => 'Too late']);
        try {
            $mediator->send(new InspectDecisionWithoutState([
                $late,
                new DeliveryScheduled('order', $late->reference),
                new DeliveryState('order', $late->reference),
            ]));
            static::fail('The closed category must reject a new address at flush.');
        } catch (SubjectErased) {
            static::assertSame($history, $events->load(StreamQuery::all())->events);
            static::assertEquals($state, $states->load(DeliveryState::class, 'order'));
        }
    }

    public function test_missing_personal_data_prevents_dispatch_and_state_writes(): void
    {
        $bus = new DecisionEventBus();
        $container = $this
            ->storedApplication(InspectDecisionWithoutState::class)
            ->withBundle(new EventsExtension())
            ->withClass(DecisionNotification::class)
            ->withService($bus, EventBusInterface::class)
            ->boot();
        $subject = new Subject('customer', '1');
        foreach ([new Record($subject, 'address', []), new Erase($subject)] as $effect) {
            try {
                $container->get('test.mediator')->send(new InspectDecisionWithoutState([
                    new DecisionOrderState('order', 'paid'),
                    new DecisionNotification('Order paid'),
                    $effect,
                ]));
                static::fail('Missing PersonalData must fail before applying any effects.');
            } catch (\LogicException $failure) {
                static::assertStringContainsString('PersonalData', $failure->getMessage());
                static::assertSame([], $bus->events);
                static::assertNull($container->get('test.state_store')->load(DecisionOrderState::class, 'order'));
            }
        }
    }

    public function test_decision_and_handles_cannot_register_the_same_subscription_twice(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('multiple handler attributes');
        $this
            ->application([DecisionNotification::class])
            ->withBundle(new EventsExtension())
            ->withService(new class {
                #[Handles]
                #[Decision]
                public function onNotification(DecisionNotification $event): void {}
            })
            ->boot();
    }

    public function test_queries_cannot_declare_decisions(): void
    {
        $query = new
            #[Query]
            class {
                #[Decision]
                public function read(): void {}
            };
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be handled by a decision');
        $this->application([$query::class])->boot();
    }

    public static function queryEffects(): iterable
    {
        $query = new GetDecisionOrderStatusQuery('order');
        yield 'bare' => [$query];
        yield 'wrapped' => [new Send($query)];
    }

    #[DataProvider('queryEffects')]
    public function test_queries_cannot_be_returned_as_decision_effects(object $effect): void
    {
        $mediator = $this
            ->storedApplication(InspectDecisionWithoutState::class, GetDecisionOrderStatusQuery::class)
            ->boot()
            ->get('test.mediator');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be a decision effect');
        $mediator->send(new InspectDecisionWithoutState($effect));
    }

    public function test_bare_and_wrapped_commands_dispatch_without_stores_and_preserve_the_decision_result(): void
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
        static::assertSame([$command], $handler->commands);
        static::assertSame($send, $mediator->send($decision));
        static::assertSame([$command, $command], $handler->commands);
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
        $mediator->send(new InspectDecisionWithoutState([$custom, $send->command, $send]), [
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
            #[Asynchronous('order.ship')]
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
            new CreateDecisionOrderCommand('other'),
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
            ->application([InspectDecisionWithoutState::class, DecisionNotification::class, ShipOrder::class])
            ->withBundle(new EventsExtension())
            ->withService($bus, EventBusInterface::class)
            ->boot()
            ->get('test.mediator');

        try {
            $mediator->send(new InspectDecisionWithoutState([
                new ShipOrder('order'),
                new DecisionNotification('Order shipped'),
            ]));
            static::fail('An unroutable command must fail the decision.');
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
        $container->get('test.state_store')->save($other);
        $this->flush($container);
        $effects = [
            $first,
            $notification,
            $event,
            new Send($second),
            $record,
            $state,
            $other,
            new Delete($other),
        ];
        $command = new InspectDecisionWithoutState($effects);
        $mediator = $container->get('test.mediator');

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
                [$second, null, 2, [$notification, $event]],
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
