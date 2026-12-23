<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventSourcedState\EventSourcedEntityLoader;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventSourcedState\Exception\UnknownEventSourcedEntityException;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCapacityChanged;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\Event\StudentEnrolled;
use Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed;
use Ultra\EventSourcedState\Tests\Example\Event\StudentTransferred;
use Ultra\EventSourcedState\Tests\Example\Event\StudentUnsubscribed;
use Ultra\EventSourcedState\Tests\Example\Event\SubscriptionPairConfirmed;
use Ultra\EventSourcedState\Tests\Example\State\CourseRosterState;
use Ultra\EventSourcedState\Tests\Example\State\CourseStudentActivityState;
use Ultra\EventSourcedState\Tests\Example\State\SubscriptionPairStatusState;
use Ultra\EventSourcedState\Tests\Support\EventSourcedStateFunctionalTestCase;
use Ultra\EventSourcedState\Tests\Support\EventSourcedStateTestContainer;
use Ultra\EventStore\DomainIdentifier as StreamIdentifier;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\PageLifetimeEventStore;
use Ultra\Testing\UltraLight;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\Events')]
#[CoversNamespace('Ultra\EventSourcedState')]
#[CoversNamespace('Ultra\EventSourcedState_Compiler')]
final class StateReconstructionTest extends EventSourcedStateFunctionalTestCase
{
    public function test_it_loads_entities_across_single_tag_and_pair_events(): void
    {
        $container = $this
            ->ultraLight()
            ->withClass(CourseStudentActivityState::class, SubscriptionPairStatusState::class)
            ->boot();

        $container
            ->eventStore()
            ->append([
                new StoredEvent(
                    'course.created',
                    ['courseId' => 'course-1', 'name' => 'Math', 'maxCapacity' => 10],
                    ['course' => 'course-1'],
                ),
                new StoredEvent('student.enrolled', ['studentId' => 'student-1'], ['student' => 'student-1']),
                new StoredEvent(
                    'student.subscribed',
                    ['courseId' => 'course-1', 'studentId' => 'student-1'],
                    ['course' => 'course-1', 'student' => 'student-1'],
                ),
                new StoredEvent(
                    'course.capacity_changed',
                    ['courseId' => 'course-1', 'maxCapacity' => 25],
                    ['course' => 'course-1'],
                ),
                new StoredEvent(
                    'student.unsubscribed',
                    ['courseId' => 'course-1', 'studentId' => 'student-1'],
                    ['course' => 'course-1', 'student' => 'student-1'],
                ),
            ]);

        $stateStore = $container->eventSourcedStateStore();
        $state = $stateStore->load(
            CourseStudentActivityState::class,
            new StreamIdentifier('course', 'course-1'),
            new StreamIdentifier('student', 'student-1'),
        );

        static::assertInstanceOf(CourseStudentActivityState::class, $state);
        static::assertSame(25, $state->maxCapacity);
        static::assertTrue($state->studentKnown);
        static::assertSame(0, $state->subscriptionDelta);
        static::assertSame(
            [
                'created',
                'student_enrolled',
                'student_subscribed',
                'capacity_changed',
                'student_unsubscribed',
            ],
            $state->applied,
        );
    }

    public function test_it_requires_all_tags_in_a_multi_tag_match_group(): void
    {
        $container = $this->ultraLight()->withClass(SubscriptionPairStatusState::class)->boot();

        $container
            ->eventStore()
            ->append([
                new StoredEvent(
                    'subscription.pair_confirmed',
                    ['courseId' => 'course-1', 'studentId' => 'student-1', 'status' => 'matched'],
                    ['course' => 'course-1', 'student' => 'student-1'],
                ),
                new StoredEvent(
                    'subscription.pair_confirmed',
                    ['courseId' => 'course-1', 'studentId' => 'student-2', 'status' => 'other-student'],
                    ['course' => 'course-1', 'student' => 'student-2'],
                ),
            ]);

        $stateStore = $container->eventSourcedStateStore();
        $state = $stateStore->load(
            SubscriptionPairStatusState::class,
            new StreamIdentifier('course', 'course-1'),
            new StreamIdentifier('student', 'student-1'),
        );

        static::assertSame(['matched'], $state->statuses);
    }

    public function test_an_empty_load_many_needs_no_read_and_guards_no_stream(): void
    {
        $journal = new PageLifetimeEventStore(new InMemoryEventStore());
        [$states, $condition] = new EventSourcedStateStore([], $journal)->loadMany([]);

        static::assertSame([], $states);
        static::assertSame(0, $journal->loads);
        static::assertTrue($condition->query->isEmpty());
    }

    public function test_load_many_shares_pages_and_guards_the_final_checkpoint_for_all_keys(): void
    {
        $journal = new PageLifetimeEventStore(new InMemoryEventStore(defaultBatchSize: 2));
        $events = new EventStoreUnitOfWork($journal);
        $store = $this->subscriptionStateStore($events);
        $event = static fn(string $student, string $status): StoredEvent => new StoredEvent(
            'subscription.pair_confirmed',
            ['courseId' => 'math', 'studentId' => $student, 'status' => $status],
            ['course' => 'math', 'student' => $student],
        );
        $journal->append([$event('ada', 'first'), $event('bob', 'second'), $event('ada', 'third')]);
        $events->append([$event('bob', 'pending')]);
        $course = new StreamIdentifier('course', 'math');
        $ada = [$course, new StreamIdentifier('student', 'ada')];
        $bob = [$course, new StreamIdentifier('student', 'bob')];

        [$states, $condition] = $store->loadMany([
            'first' => [SubscriptionPairStatusState::class, $ada],
            7 => [SubscriptionPairStatusState::class, $bob],
        ]);

        static::assertSame(2, $journal->loads);
        static::assertSame(0, $journal->maxRetainedEvents);
        static::assertSame(['first', 7], array_keys($states));
        static::assertSame(['first', 'third'], $states['first']->statuses);
        static::assertSame(['second', 'pending'], $states[7]->statuses);
        static::assertEquals($store->load(SubscriptionPairStatusState::class, ...$ada), $states['first']);
        $journal->append([$event('other', 'unrelated')]);
        $journal->append([], $condition);
        $journal->append([$event('bob', 'changed')]);
        $this->expectException(ConcurrencyException::class);
        $journal->append([], $condition);
    }

    #[DataProvider('stateHistories')]
    public function test_it_reconstructs_states_in_batches_and_applies_pending_events_once(
        int $persistedCount,
        int $pendingCount,
    ): void {
        $persistedEvents = [];
        $pendingEvents = [];
        $statuses = [];
        for ($i = 1; $i <= ($persistedCount + $pendingCount); ++$i) {
            $statuses[] = $status = 'status-' . $i;
            $event = new StoredEvent(
                'subscription.pair_confirmed',
                ['courseId' => 'course-1', 'studentId' => 'student-1', 'status' => $status],
                ['course' => 'course-1', 'student' => 'student-1'],
            );
            if ($i <= $persistedCount) {
                $persistedEvents[] = $event;
            } else {
                $pendingEvents[] = $event;
            }
        }
        $eventStore = new PageLifetimeEventStore(new InMemoryEventStore(defaultBatchSize: 2));
        $eventStore->append($persistedEvents);
        $loadingStore = $eventStore;
        if (0 < $pendingCount) {
            $loadingStore = new EventStoreUnitOfWork($eventStore);
            $loadingStore->append($pendingEvents);
        }
        $stateStore = $this->subscriptionStateStore($loadingStore);

        $state = $stateStore->load(
            SubscriptionPairStatusState::class,
            new StreamIdentifier('course', 'course-1'),
            new StreamIdentifier('student', 'student-1'),
        );

        static::assertSame($statuses, $state->statuses);
        static::assertSame(0, $eventStore->maxRetainedEvents);
    }

    /** @return iterable<string, array{int, int}> */
    public static function stateHistories(): iterable
    {
        yield 'empty stream' => [0, 0];
        yield 'partial first page' => [1, 0];
        yield 'full first page' => [2, 0];
        yield 'partial second page' => [3, 0];
        yield 'full second page' => [4, 0];
        yield 'partial third page' => [5, 0];
        yield 'pending events only beyond a page' => [0, 3];
        yield 'pending event fills the first page' => [1, 1];
        yield 'pending events after a full page' => [2, 2];
        yield 'pending events after two full pages' => [4, 2];
        yield 'pending events after a partial third page' => [5, 2];
    }

    public function test_it_loads_events_matched_through_a_tag_alias_with_the_value_of_the_aliased_tag(): void
    {
        $container = $this->ultraLight()->withClass(CourseRosterState::class)->boot();

        $container
            ->eventStore()
            ->append([
                new StoredEvent(
                    'student.subscribed',
                    ['courseId' => 'course-1', 'studentId' => 'ada'],
                    ['course' => 'course-1', 'student' => 'ada'],
                ),
                new StoredEvent(
                    'student.subscribed',
                    ['courseId' => 'course-2', 'studentId' => 'grace'],
                    ['course' => 'course-2', 'student' => 'grace'],
                ),
                new StoredEvent(
                    'student.transferred',
                    ['studentId' => 'ada', 'previousCourseId' => 'course-1', 'courseId' => 'course-2'],
                    ['student' => 'ada', 'previousCourse' => 'course-1', 'course' => 'course-2'],
                ),
                new StoredEvent(
                    'student.transferred',
                    ['studentId' => 'linus', 'previousCourseId' => 'course-3', 'courseId' => 'course-4'],
                    ['student' => 'linus', 'previousCourse' => 'course-3', 'course' => 'course-4'],
                ),
            ]);

        $stateStore = $container->eventSourcedStateStore();

        static::assertSame(
            [],
            $stateStore->load(CourseRosterState::class, new StreamIdentifier('course', 'course-1'))->studentIds,
        );
        static::assertSame(
            ['grace', 'ada'],
            $stateStore->load(CourseRosterState::class, new StreamIdentifier('course', 'course-2'))->studentIds,
        );
    }

    public function test_it_requires_an_event_store_to_load_entities(): void
    {
        $loader = new class implements EventSourcedEntityLoader {
            public function query(StreamIdentifier ...$identifiers): StreamQuery
            {
                return StreamQuery::forStream(new StreamIdentifier('course', 'course-1'));
            }

            public function create(): object
            {
                return new \stdClass();
            }

            public function apply(object $state, iterable $events, StreamQuery $query): void {}
        };

        $stateStore = new EventSourcedStateStore([
            CourseStudentActivityState::class => $loader,
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'EventSourcedStateStore cannot load '
            . CourseStudentActivityState::class
            . ' because no event store was configured.',
        );

        $stateStore->load(
            CourseStudentActivityState::class,
            new StreamIdentifier('course', 'course-1'),
            new StreamIdentifier('student', 'student-1'),
        );
    }

    public function test_it_throws_for_unknown_event_sourced_entities(): void
    {
        $container = $this->ultraLight()->withClass(CourseStudentActivityState::class)->boot();
        $stateStore = $container->eventSourcedStateStore();

        $unknownStateClass = new class {};

        $this->expectException(UnknownEventSourcedEntityException::class);

        $stateStore->load($unknownStateClass::class);
    }

    private function subscriptionStateStore(EventStore $events): EventSourcedStateStore
    {
        return $this
            ->ultraLight()
            ->withClass(SubscriptionPairStatusState::class)
            ->withService($events)
            ->withAlias(EventStore::class, $events::class)
            ->boot()
            ->eventSourcedStateStore();
    }

    /** @return UltraLight<EventSourcedStateTestContainer> */
    private function ultraLight(): UltraLight
    {
        return $this->eventSourcedStateUltraLight(self::eventClasses());
    }

    /** @return list<class-string> */
    private static function eventClasses(): array
    {
        return [
            CourseCreated::class,
            CourseCapacityChanged::class,
            StudentEnrolled::class,
            StudentSubscribed::class,
            StudentUnsubscribed::class,
            SubscriptionPairConfirmed::class,
            StudentTransferred::class,
        ];
    }
}
