<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\PageLifetimeEventStore;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\StatefulMessageHandling\Violation;

final class DependentStateLoadingTest extends DecisionTestCase
{
    public function test_a_missing_dependent_tag_skips_the_whole_state(): void
    {
        $container = $this->multiTagApplication(InspectDependentMultiTagActivity::class)->boot();
        static::assertNull($container->get('test.mediator')->send(new InspectDependentMultiTagActivity(
            'course',
            'ada',
        )));
    }

    public function test_reader_distinguishes_a_missing_dependent_id_from_an_empty_history(): void
    {
        $container = $this->dependentApplication(JoinDependentCompany::class, CountDependentSeats::class)->boot();
        $mediator = $container->get('test.mediator');
        $query = new CountDependentSeats('ada');
        static::assertNull($mediator->send($query));
        $mediator->send(new JoinDependentCompany('ada', 'acme'));
        static::assertSame(0, $mediator->send($query));
    }

    public function test_reader_shares_each_page_in_a_dependent_round_without_registering_conditions(): void
    {
        $journal = new PageLifetimeEventStore(new InMemoryEventStore(defaultBatchSize: 2));
        $events = new EventStoreUnitOfWork($journal);
        $container = $this
            ->multiTagApplication(ReadMemberActivity::class)
            ->withService($events)
            ->withAlias(EventStore::class, EventStoreUnitOfWork::class)
            ->boot();
        $journal->append([
            new Event(
                'dependent_binding.member_joined',
                ['memberId' => 'member', 'companyId' => 'ada'],
                ['member' => 'member'],
            ),
            new Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'ada'],
                ['course' => 'course', 'student' => 'ada'],
            ),
            new Event(
                'student.subscribed',
                ['courseId' => 'other', 'studentId' => 'ada'],
                ['course' => 'other', 'student' => 'ada'],
            ),
            new Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'grace'],
                ['course' => 'course', 'student' => 'grace'],
            ),
        ]);

        static::assertSame([3, 1], $container->get('test.mediator')->send(new ReadMemberActivity('course', 'member')));
        // One member page, then two pages shared by the activity and pair.
        static::assertSame(3, $journal->loads);
        static::assertFalse($events->hasPendingChanges());
    }

    #[DataProvider('multiTagBindings')]
    public function test_each_tag_can_depend_on_a_loaded_state_even_when_parameters_are_reversed(string $commandClass): void
    {
        $container = $this->multiTagApplication($commandClass)->boot();
        $store = $container->get(InMemoryEventStore::class);
        $store->append([
            new \Ultra\EventStore\Event(
                'dependent_binding.member_joined',
                ['memberId' => 'member', 'companyId' => 'ada'],
                ['member' => 'member'],
            ),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'ada'],
                ['course' => 'course', 'student' => 'ada'],
            ),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'other', 'studentId' => 'ada'],
                ['course' => 'other', 'student' => 'ada'],
            ),
        ]);
        $command = InspectBoundMultiTagActivity::class === $commandClass
            ? new $commandClass(new NestedCourseReference('course'), 'member')
            : new $commandClass('course', 'member');
        static::assertSame(1, $container->get('test.mediator')->send($command));

        $store->append([new \Ultra\EventStore\Event(
            'dependent_binding.member_joined',
            ['memberId' => 'member', 'companyId' => 'grace'],
            ['member' => 'member'],
        )]);
        static::assertSame(0, $container->get('test.mediator')->send($command));
    }

    public static function multiTagBindings(): iterable
    {
        yield 'method by convention on second tag' => [InspectDependentMultiTagActivity::class];
        yield 'tag-specific property and dependent method' => [InspectBoundMultiTagActivity::class];
    }

    public function test_independent_states_replay_the_shared_round_and_observe_prior_decisions(): void
    {
        $container = $this->courseApplication()->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new \Ultra\StatefulMessageHandling\Tests\Example\Command\CreateCourseCommand(
            'course',
            'Math',
            1,
        ));
        $subscribe = new \Ultra\StatefulMessageHandling\Tests\Example\Command\SubscribeStudentToCourseCommand(
            'course',
            'ada',
        );
        $effects = [new \Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed('course', 'ada')];
        static::assertEquals($effects, $mediator->send($subscribe));
        try {
            $mediator->send(new \Ultra\StatefulMessageHandling\Tests\Example\Command\SubscribeStudentToCourseCommand(
                'course',
                'grace',
            ));
            static::fail('A rejected decision must append no effects.');
        } catch (InvariantViolation $exception) {
            static::assertSame(
                ['course.full'],
                array_map(static fn(Violation $v): string => $v->code, $exception->violations),
            );
        }
        static::assertEquals(
            [new \Ultra\EventSourcedState\Tests\Example\Event\StudentUnsubscribed('course', 'ada')],
            $mediator->send(new \Ultra\StatefulMessageHandling\Tests\Example\Command\UnsubscribeStudentFromCourseCommand(
                'course',
                'ada',
            )),
        );
        static::assertCount(
            3,
            $container->get(InMemoryEventStore::class)->load(StreamQuery::forStream(new DomainIdentifier(
                'course',
                'course',
            )))->events,
        );
        static::assertCount(
            2,
            $container->get(InMemoryEventStore::class)->load(StreamQuery::forStream(new DomainIdentifier(
                'student',
                'ada',
            )))->events,
        );
        static::assertEquals($effects, $mediator->send($subscribe));
    }

    #[DataProvider('eventBindings')]
    public function test_derived_identifiers_select_the_state_used_by_the_decision(string $commandClass): void
    {
        $container = $this->dependentApplication(JoinDependentCompany::class, $commandClass)->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new JoinDependentCompany('ada', 'acme'));
        $mediator->send(new JoinDependentCompany('grace', 'acme'));
        $command = TakeDependentSeatForCompany::class === $commandClass
            ? new $commandClass('ada', 'acme', '2026-09')
            : new $commandClass('ada', '2026-09');
        static::assertEquals(new DependentSeatTaken('acme@2026-09', 'ada'), $mediator->send($command));
        static::assertCount(
            1,
            $container->get(InMemoryEventStore::class)->load(StreamQuery::forStream(new DomainIdentifier(
                'companyMonth',
                'acme@2026-09',
            )))->events,
        );
        if (TakeDependentSeatForCompany::class !== $commandClass) {
            $this->expectException(InvariantViolation::class);
            $mediator->send(new $commandClass('grace', '2026-09'));
        }
    }

    public static function eventBindings(): iterable
    {
        yield 'explicit source method' => [TakeDependentSeat::class];
        yield 'conventional source method' => [TakeDependentSeatByConvention::class];
        yield 'parameterless method' => [TakeDependentSeatForCompany::class];
    }

    public function test_rounds_follow_dependencies_even_when_handler_parameters_are_reversed(): void
    {
        $container = $this->storedApplication(ChargeDependentMinutes::class, GetDependentUsage::class)->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        $database->seedRow('dependent_members', 'member_id', ['member_id' => 'ada', 'company_id' => 'acme']);
        $database->seedRow('dependent_companies', 'company_id', ['company_id' => 'acme', 'monthly_minutes' => 120]);
        $mediator = $container->get('test.mediator');
        static::assertNull($mediator->send(new GetDependentUsage('ada', '2026-09')));
        static::assertEquals(
            new DependentUsageRow('acme@2026-09', 60),
            $mediator->send(new ChargeDependentMinutes('ada', '2026-09', 60)),
        );
        static::assertEquals(
            new DependentUsageRow('acme@2026-09', 90),
            $mediator->send(new ChargeDependentMinutes('ada', '2026-09', 30)),
        );
        static::assertSame(90, $mediator->send(new GetDependentUsage('ada', '2026-09')));
        try {
            $mediator->send(new ChargeDependentMinutes('ada', '2026-09', 60));
            static::fail('The decision must use the previously buffered dependent state.');
        } catch (InvariantViolation $exception) {
            static::assertEquals(
                [new Violation('quota.exceeded', 'acme@2026-09 would use 150 minutes.')],
                $exception->violations,
            );
        }
    }

    #[DataProvider('missingSources')]
    public function test_missing_sources_skip_dependent_loads_and_propagate_null(string $memberId, array $codes): void
    {
        $container = $this->storedApplication(ChargeDependentMinutes::class, GetDependentUsage::class)->boot();
        $container->get(InMemoryRowDatabase::class)->seedRow('dependent_members', 'member_id', [
            'member_id' => 'orphan',
            'company_id' => 'unknown',
        ]);
        $mediator = $container->get('test.mediator');
        try {
            $mediator->send(new ChargeDependentMinutes($memberId, '2026-09', 10));
            static::fail('Missing dependencies must reject the decision.');
        } catch (InvariantViolation $exception) {
            static::assertSame($codes, array_map(static fn(Violation $v): string => $v->code, $exception->violations));
        }
        static::assertNull($mediator->send(new GetDependentUsage($memberId, '2026-09')));
        static::assertNull($container->get('test.state_store')->load(DependentUsageRow::class, 'unknown@2026-09'));
    }

    public static function missingSources(): iterable
    {
        yield 'first round missing' => ['nobody', ['member.missing', 'company.missing', 'usage.missing']];
        yield 'second round missing' => ['orphan', ['company.missing', 'usage.missing']];
    }
}
