<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Events\EventsExtension;
use Ultra\EventSourcedState\EventSourcedStateExtension;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventSourcedState\Tests\Example\State\CourseStudentActivityState;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Exception\ConcurrencyException as EventConcurrencyException;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalData;
use Ultra\StatefulMessageHandling\Delete;
use Ultra\StatefulMessageHandling\DeleteIfPresent;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipOrder;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class ReadConsistencyTest extends DecisionTestCase
{
    public function test_a_shared_decision_round_replays_the_same_history_as_a_direct_load(): void
    {
        $container = $this
            ->multiTagApplication(InspectMultiTagActivity::class)
            ->withService(new InMemoryEventStore(defaultBatchSize: 2), InMemoryEventStore::class)
            ->withAlias('test.states', EventSourcedStateStore::class)
            ->boot();
        $subscription = new Event(
            'student.subscribed',
            ['courseId' => 'course', 'studentId' => 'ada'],
            ['course' => 'course', 'student' => 'ada'],
        );
        $container->get(InMemoryEventStore::class)->append(array_fill(0, 3, $subscription));
        $activity = $container->get('test.states')->load(
            CourseStudentActivityState::class,
            new DomainIdentifier('course', 'course'),
            new DomainIdentifier('student', 'ada'),
        );
        static::assertSame(3, $activity->subscriptionDelta);
        static::assertSame(
            [0, false, 3, 3, 0],
            $container->get('test.mediator')->send(new InspectMultiTagActivity('course', 'ada')),
        );
    }

    private static function membership(string $company): Event
    {
        return new Event(
            'dependent_binding.member_joined',
            ['memberId' => 'ada', 'companyId' => $company],
            ['member' => 'ada'],
        );
    }

    public function test_a_command_after_a_long_history_uses_the_final_checkpoint(): void
    {
        $container = $this->delegationApplication()->withClass(JoinDependentCompany::class)->boot();
        $journal = $container->get('test.journal');
        $journal->append(array_fill(0, 3, self::membership('acme')));
        $container->get('test.mediator')->send(new DelegateForMember('ada', new JoinDependentCompany('ada', 'globex')));
        static::assertSame('globex', $journal->load(StreamQuery::all(), batchSize: 4)->events[3]->payload['companyId']);
    }

    public static function standaloneWrites(): iterable
    {
        yield 'stored state' => [false, false];
        yield 'personal data' => [true, false];
        yield 'stale stored state' => [false, true];
        yield 'stale personal data' => [true, true];
    }

    #[DataProvider('standaloneWrites')]
    public function test_a_standalone_write_requires_current_event_history(bool $personal, bool $concurrent): void
    {
        $memory = new InMemoryStorage();
        $database = new InMemoryRowDatabase();
        $data = new PersonalData(new InMemoryPersonalDataStorage($memory));
        $container = $this
            ->delegationApplication($database)
            ->withClass(SaveMemberCompany::class, DependentMemberRow::class)
            ->withBundle(new UnitOfWorkExtension())
            ->withService(new InMemoryTransactionManager($memory, $database), TransactionManager::class)
            ->withService($data)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
        $journal = $container->get('test.journal');
        $journal->append(array_fill(0, 2, self::membership('acme')));
        if (!$concurrent) {
            $journal->append([self::membership('globex')]);
        }
        $effect = null;
        try {
            $container->get('test.work')->run(function () use (
                $container,
                $personal,
                $journal,
                $concurrent,
                &$effect,
            ): void {
                $effect = $container->get('test.mediator')->send(new SaveMemberCompany('ada', $personal));
                if ($concurrent) {
                    $journal->append([self::membership('globex')]);
                }
            });
            static::assertFalse($concurrent, 'A change before flush must invalidate the write.');
        } catch (EventConcurrencyException) {
            static::assertTrue($concurrent);
        }
        if ($personal) {
            if ($concurrent) {
                $this->expectException(\UnexpectedValueException::class);
                $this->expectExceptionMessage('Unknown personal data reference.');
            }
            static::assertSame(['id' => 'globex'], $data->resolve($effect->reference));
        } else {
            static::assertSame(
                $concurrent ? false : ['company_id' => 'globex'],
                $database->row('dependent_members', 'member_id', 'ada', ['company_id']),
            );
        }
    }

    /** @return \Ultra\Testing\UltraLight<\Ultra\Testing\UltraLightContainer> */
    private function delegationApplication(?InMemoryRowDatabase $database = null): \Ultra\Testing\UltraLight
    {
        return $this
            ->application([
                DelegateForMember::class,
                ReserveWhileMemberMoves::class,
                DependentMemberState::class,
                DependentMemberJoined::class,
                DependentSeatTaken::class,
                InMemoryEventStore::class,
            ], database: $database)
            ->withBundle(new EventsExtension(), new EventSourcedStateExtension(), $this->smallEventPages())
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
                array_column($store->load(StreamQuery::all())->events, 'eventType'),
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
        $events = $container->get('test.journal')->load(StreamQuery::all())->events;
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
                $store->load(StreamQuery::forStream(new DomainIdentifier('course', 'course')))->events,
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
        static::assertCount($conflicts ? 1 : 2, $store->load(StreamQuery::all())->events);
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
                $container->get(InMemoryEventStore::class)->load(StreamQuery::forStream(new DomainIdentifier(
                    'companyMonth',
                    'acme@2026-09',
                )))->events,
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
                $container->get(InMemoryEventStore::class)->load(StreamQuery::forStream(new DomainIdentifier(
                    'day',
                    'monday',
                ))->ofTypes('alias_decision.desk_booked'))->events,
            );
        }
    }

    #[DataProvider('readObservations')]
    public function test_stored_reads_are_expected_through_flush(
        bool $exists,
        Delete|DeleteIfPresent|null $effect = null,
    ): void {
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
        yield 'optional deletion after observation' => [true, new DeleteIfPresent(DecisionOrderState::class, 'order')];
        yield 'optional deletion after miss' => [false, new DeleteIfPresent(DecisionOrderState::class, 'order')];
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
