<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Events\EventsExtension;
use Ultra\EventSourcedState\EventSourcedStateExtension;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Exception\ConcurrencyException as EventConcurrencyException;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\Delete;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipOrder;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class ReadConsistencyTest extends DecisionTestCase
{
    /** @return \Ultra\Testing\UltraLight<\Ultra\Testing\UltraLightContainer> */
    private function delegationApplication(): \Ultra\Testing\UltraLight
    {
        return $this
            ->application([
                DelegateForMember::class,
                ReserveWhileMemberMoves::class,
                DependentMemberState::class,
                DependentMemberJoined::class,
                DependentSeatTaken::class,
                InMemoryEventStore::class,
            ])
            ->withBundle(new EventsExtension(), new EventSourcedStateExtension())
            ->withService(new DecisionEventBus(), EventBusInterface::class)
            ->withAlias('test.journal', InMemoryEventStore::class)
            ->withAlias(EventStore::class, InMemoryEventStore::class);
    }

    #[DataProvider('dispatchModes')]
    public function test_a_parent_read_guards_a_nested_command_append(bool $buffered): void
    {
        $app = $this->delegationApplication();
        $container = ($buffered ? $app->withBundle(new UnitOfWorkExtension()) : $app)->boot();
        $mediator = $container->get('test.mediator');
        try {
            $mediator->send(
                new DelegateForMember('ada', new Send(new DelegateForMember('bob', new ReserveWhileMemberMoves()))),
            );
            static::fail('A change during the child decision must invalidate the parent read.');
        } catch (EventConcurrencyException) {
            $store = $container->get('test.journal');
            static::assertSame(
                ['dependent_binding.member_joined'],
                array_column($store->load(StreamQuery::all())->await()->events, 'eventType'),
            );
        }
    }

    public static function dispatchModes(): iterable
    {
        yield 'direct' => [false];
        yield 'shared unit of work' => [true];
    }

    public function test_sibling_commands_can_update_the_parent_stream_in_one_flush(): void
    {
        $container = $this
            ->delegationApplication()
            ->withClass(JoinDependentCompany::class)
            ->withBundle(new UnitOfWorkExtension())
            ->boot();
        $container->get('test.mediator')->send(new DelegateForMember('ada', [
            new Send(new JoinDependentCompany('ada', 'acme')),
            new JoinDependentCompany('ada', 'globex'),
        ]));
        $events = $container->get('test.journal')->load(StreamQuery::all())->await()->events;
        static::assertSame(['acme', 'globex'], array_column(array_column($events, 'payload'), 'companyId'));
    }

    public function test_a_parent_read_guards_enqueue_even_without_a_journal_write(): void
    {
        $handler = new class {
            #[Handles]
            #[Asynchronous('order.ship')]
            public function ship(ShipOrder $command): void {}
        };
        $container = $this
            ->delegationApplication()
            ->withBundle(new UnitOfWorkExtension(), new QueueExtension())
            ->withService($handler)
            ->withClass(InMemoryQueue::class)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
        $decision = new DelegateForMember('ada', new Send(new ShipOrder('order')));
        $mediator = $container->get('test.mediator');
        $worker = $container->get(QueueWorker::class);
        try {
            $container->get('test.work')->run(function () use ($container, $mediator, $decision): void {
                $mediator->send($decision);
                $container->get('test.journal')->append([new \Ultra\EventStore\Event(
                    'dependent_binding.member_joined',
                    ['memberId' => 'ada', 'companyId' => 'globex'],
                    ['member' => 'ada'],
                )]);
            });
            static::fail('A change before flush must prevent enqueue.');
        } catch (EventConcurrencyException) {
            static::assertFalse($worker->processOne());
        }
        $mediator->send($decision);
        static::assertSame(1, $worker->drain());
    }

    public function test_a_change_to_a_multi_tag_identity_source_invalidates_the_final_append(): void
    {
        $container = $this->multiTagApplication(SubscribeDependentPairWhileMemberMoves::class)->boot();
        $store = $container->get(InMemoryEventStore::class);
        $store->append([new \Ultra\EventStore\Event(
            'dependent_binding.member_joined',
            ['memberId' => 'member', 'companyId' => 'ada'],
            ['member' => 'member'],
        )]);
        try {
            $container->get('test.mediator')->send(new SubscribeDependentPairWhileMemberMoves('course', 'member'));
            static::fail('A concurrent source change must invalidate the derived pair identity.');
        } catch (EventConcurrencyException) {
            static::assertSame(
                [],
                $store->load(StreamQuery::forStream(new DomainIdentifier('course', 'course')))->await()->events,
            );
        }
    }

    public function test_only_alias_changes_in_scope_invalidate_the_append(): void
    {
        $container = $this->multiTagApplication(
            StudentScopedCourses::class,
            SubscribeWhileScopedHistoryChanges::class,
        )->boot();
        $mediator = $container->get('test.mediator');
        static::assertInstanceOf(
            \Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed::class,
            $mediator->send(new SubscribeWhileScopedHistoryChanges('c', 'ada', 'grace')),
        );
        $this->expectException(EventConcurrencyException::class);
        $mediator->send(new SubscribeWhileScopedHistoryChanges('c', 'ada', 'ada'));
    }

    #[DataProvider('multiTagChanges')]
    public function test_every_multi_tag_query_branch_guards_the_final_append(
        \Ultra\EventStore\Event $concurrent,
        bool $conflicts,
    ): void {
        $container = $this->multiTagApplication(SubscribeWhileMultiTagHistoryChanges::class)->boot();
        $store = $container->get(InMemoryEventStore::class);
        try {
            $result = $container->get('test.mediator')->send(new SubscribeWhileMultiTagHistoryChanges(
                'course',
                'ada',
                $concurrent,
            ));
            static::assertFalse($conflicts, 'A change selected by either state must invalidate the decision.');
            static::assertEquals(
                new \Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed('course', 'ada'),
                $result,
            );
        } catch (EventConcurrencyException) {
            static::assertTrue($conflicts, 'A change outside both states must allow the append.');
        }
        static::assertCount($conflicts ? 1 : 2, $store->load(StreamQuery::all())->await()->events);
    }

    public static function multiTagChanges(): iterable
    {
        yield 'course branch' => [
            new \Ultra\EventStore\Event(
                'course.capacity_changed',
                ['courseId' => 'course', 'maxCapacity' => 5],
                ['course' => 'course'],
            ),
            true,
        ];
        yield 'student branch' => [
            new \Ultra\EventStore\Event('student.enrolled', ['studentId' => 'ada'], ['student' => 'ada']),
            true,
        ];
        yield 'combined branch' => [
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'ada'],
                ['course' => 'course', 'student' => 'ada'],
            ),
            true,
        ];
        yield 'combined alias branch' => [
            new \Ultra\EventStore\Event(
                'student.transferred',
                ['studentId' => 'ada', 'previousCourseId' => 'course', 'courseId' => 'other'],
                ['student' => 'ada', 'previousCourse' => 'course', 'course' => 'other'],
            ),
            true,
        ];
        yield 'outside combined alias branch' => [
            new \Ultra\EventStore\Event(
                'student.transferred',
                ['studentId' => 'grace', 'previousCourseId' => 'course', 'courseId' => 'other'],
                ['student' => 'grace', 'previousCourse' => 'course', 'course' => 'other'],
            ),
            false,
        ];
    }

    public function test_all_event_loading_rounds_guard_the_final_append(): void
    {
        $container = $this->dependentApplication(
            JoinDependentCompany::class,
            TakeDependentSeatWhileMemberMoves::class,
        )->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new JoinDependentCompany('ada', 'acme'));
        try {
            $mediator->send(new TakeDependentSeatWhileMemberMoves('ada', '2026-09'));
            static::fail('A change to the source state must invalidate the dependent decision.');
        } catch (EventConcurrencyException) {
            static::assertSame(
                [],
                $container
                    ->get(InMemoryEventStore::class)
                    ->load(StreamQuery::forStream(new DomainIdentifier('companyMonth', 'acme@2026-09')))
                    ->await()
                    ->events,
            );
        }
    }

    public function test_alias_matched_events_are_part_of_the_decision_append_condition(): void
    {
        $container = $this->application([
            AliasDayDesksState::class,
            BookAliasDeskWhileAnotherMovesAway::class,
        ], [AliasDeskBooked::class, AliasDeskMoved::class])->boot();
        try {
            $container->get('test.mediator')->send(new BookAliasDeskWhileAnotherMovesAway('monday', 'desk'));
            static::fail('An event selected through the alias must invalidate the decision.');
        } catch (EventConcurrencyException) {
            static::assertSame(
                [],
                $container
                    ->get(InMemoryEventStore::class)
                    ->load(StreamQuery::forStream(new DomainIdentifier('day', 'monday'))->ofTypes(
                        'alias_decision.desk_booked',
                    ))
                    ->await()
                    ->events,
            );
        }
    }

    public function test_a_required_miss_leaves_only_earlier_parameters_observed(): void
    {
        $container = $this->storedApplication(CompareStoredOrders::class)->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'first', 'status' => 'paid']);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'last', 'status' => 'open']);
        try {
            $container->get('test.mediator')->send(new CompareStoredOrders('first', 'missing', 'last'));
            static::fail('A required state must exist.');
        } catch (\Ultra\StateStore\Exception\StateNotFoundException $error) {
            static::assertStringContainsString('missing', $error->getMessage());
        }

        static::assertTrue($container->get('test.state_tables')->hasPendingChanges());
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'missing', 'status' => 'new']);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'last', 'status' => 'changed']);
        $this->flush($container);
    }

    public function test_repeated_ids_preserve_the_position_of_a_nullable_missing_parameter(): void
    {
        $container = $this->storedApplication(CompareStoredOrders::class)->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'one', 'status' => 'paid']);
        static::assertSame(
            ['paid', 'paid', null],
            $container->get('test.mediator')->send(new CompareStoredOrders('one', 'one', 'other')),
        );
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'other', 'status' => 'new']);
        $this->expectException(ConcurrencyException::class);
        $this->flush($container);
    }

    #[DataProvider('readObservations')]
    public function test_stored_reads_are_expected_through_flush(bool $exists, ?Delete $effect = null): void
    {
        $container = $this->inspectedApplication('stored')->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        if ($exists) {
            $database->seedRow('decision_orders', 'order_id', ['order_id' => 'order', 'status' => 'paid']);
        }
        $container->get('test.mediator')->send(new InspectDecisionOrder('order', $effect));
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'order', 'status' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        $this->flush($container);
    }

    public static function readObservations(): iterable
    {
        yield 'loaded' => [true];
        yield 'deleted' => [true, new Delete(new DecisionOrderState('order', 'paid'))];
        yield 'missing' => [false];
    }

    #[DataProvider('sourceRounds')]
    public function test_loaded_stored_sources_guard_flush_even_when_only_the_dependent_state_is_saved(
        string $table,
        string $column,
        array $concurrent,
    ): void {
        $container = $this->storedApplication(ChargeDependentMinutes::class)->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        $database->seedRow('dependent_members', 'member_id', ['member_id' => 'ada', 'company_id' => 'acme']);
        $database->seedRow('dependent_companies', 'company_id', ['company_id' => 'acme', 'monthly_minutes' => 120]);
        $container->get('test.mediator')->send(new ChargeDependentMinutes('ada', '2026-09', 10));
        $database->seedRow($table, $column, $concurrent);
        try {
            $this->flush($container);
            static::fail('Every source read must remain protected until flush.');
        } catch (ConcurrencyException) {
            static::assertFalse($database->row(
                'dependent_usages',
                'company_month_id',
                'acme@2026-09',
                ['used_minutes'],
            ));
        }
    }

    public static function sourceRounds(): iterable
    {
        yield 'member round' => ['dependent_members', 'member_id', ['member_id' => 'ada', 'company_id' => 'globex']];
        yield 'company round' => [
            'dependent_companies',
            'company_id',
            ['company_id' => 'acme', 'monthly_minutes' => 5],
        ];
    }
}
