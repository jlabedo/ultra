<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\AssertionFailedError;
use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\Event;
use Ultra\Events\Attribute\OccurredAt;
use Ultra\Events\EventsExtension;
use Ultra\EventSourcedState\EventSourcedStateExtension;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventSourcedState\Tests\Example\State\StudentSubscriptionState;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Attribute\EventHandler;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\DecisionMode;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Testing\DecisionScenario;
use Ultra\StatefulMessageHandling\Tests\Example\Command\CreateCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Example\Command\SubscribeStudentToCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\StatickClock;
use Ultra\Time\SystemClock;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class DecisionScenarioTest extends DecisionTestCase
{
    public function test_given_history_is_replayed_without_publication_and_each_send_observes_only_its_appends(): void
    {
        $listener = new RecordedCourseCreations();
        $scenario = $this->scenario($listener);
        $command = new SubscribeStudentToCourseCommand('c', 's');
        $subscription = new StudentSubscribed('c', 's');

        $scenario
            ->givenEvents(new CourseCreated('c', 'Math', 1))
            ->whenSent($command, [DecisionMode::CONTEXT_KEY => DecisionMode::CHECK])
            ->thenReturned([])
            ->thenAppended();
        static::assertSame([], $listener->tenants);

        $scenario->whenSent($command)->thenAppended($subscription)->thenReturned([$subscription]);
        $scenario->whenSent($command)->thenViolates('course.full', 'student.already_subscribed')->thenAppended();
    }

    public function test_seeded_history_preserves_the_event_instant_and_falls_back_to_the_scenario_clock(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-03-04T05:06:07.123456Z'));
        $container = $this
            ->application([
                DecisionScenario::class,
                CourseCreated::class,
                CourseClosed::class,
                InMemoryEventStore::class,
            ])
            ->withBundle(new EventsExtension(), new UnitOfWorkExtension())
            ->withAlias(EventStore::class, InMemoryEventStore::class)
            ->withService($clock, ClockInterface::class)
            ->withAlias('test.scenario', DecisionScenario::class)
            ->withAlias('test.events', EventStore::class)
            ->boot();

        $closedAt = new \DateTimeImmutable('2026-03-04T08:30:00.654321+03:00');
        $container->get('test.scenario')->givenEvents(
            new CourseCreated('c', 'Math', 1),
            new CourseClosed('c', $closedAt),
        );

        $history = $container->get('test.events')->load(StreamQuery::all())->events;
        static::assertEquals($clock->instant(), $history[0]->occurredAt);
        static::assertEquals(Instant::fromDateTime($closedAt), $history[1]->occurredAt);
    }

    public function test_nested_commands_contribute_real_appends_and_receive_the_dispatch_context(): void
    {
        $listener = new RecordedCourseCreations();
        $scenario = $this->scenario($listener);
        $send = new Send(new CreateCourseCommand('c', 'Math', 4));
        $step = $scenario->whenSent(new InspectDecisionWithoutState($send), MessageContext::fromArray([
            'tenant' => 'acme',
        ]));

        $step->thenReturned($send)->thenAppended(new CourseCreated('c', 'Math', 4));
        static::assertSame(['acme'], $listener->tenants);
        $scenario->whenSent(new CreateCourseCommand('d', 'Art', 2))->thenAppended(new CourseCreated('d', 'Art', 2));
        $step->thenAppended(new CourseCreated('c', 'Math', 4));
    }

    public function test_history_and_new_appends_can_each_span_several_store_pages(): void
    {
        $before = $after = [];
        for ($i = 0; $i < 1001; ++$i) {
            $before[] = new StudentSubscribed('old', (string) $i);
            $after[] = new StudentSubscribed('new', (string) $i);
        }

        $this
            ->scenario()
            ->givenEvents(...$before)
            ->whenSent(new InspectDecisionWithoutState($after))
            ->thenAppended(...$after);
    }

    public function test_publication_only_events_are_returned_but_not_appended(): void
    {
        $notification = new DecisionNotification('Course changed');
        $this
            ->scenario()
            ->whenSent(new InspectDecisionWithoutState($notification))
            ->thenReturned($notification)
            ->thenAppended();
    }

    public function test_invalid_history_leaves_no_partial_seed(): void
    {
        $scenario = $this->scenario();
        try {
            $scenario->givenEvents(new CourseCreated('c', 'Math', 1), new DecisionNotification('Course changed'));
            static::fail('A publication-only event cannot be part of persisted history.');
        } catch (\InvalidArgumentException $exception) {
            static::assertStringContainsString('domain identifier', $exception->getMessage());
        }

        $scenario->whenSent(new SubscribeStudentToCourseCommand('c', 's'))->thenViolates('course.not_found');
    }

    public function test_rejected_child_discards_parent_writes_in_both_stores(): void
    {
        $scenario = $this->scenario();
        $scenario
            ->whenSent(new InspectDecisionWithoutState([
                new DecisionOrderState('order', 'paid'),
                new CourseCreated('c', 'Math', 1),
                new Send(new SubscribeStudentToCourseCommand('missing', 's')),
            ]))
            ->thenViolates('course.not_found')
            ->thenMissing(DecisionOrderState::class, 'order')
            ->thenAppended();

        $scenario->whenSent(new CreateCourseCommand('c', 'Math', 1))->thenAppended(new CourseCreated('c', 'Math', 1));
    }

    public function test_empty_assertions_cannot_hide_a_rejection(): void
    {
        $step = $this->scenario()->whenSent(new SubscribeStudentToCourseCommand('missing', 's'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('course.not_found');
        $step->thenAppended();
    }

    public function test_unexpected_exceptions_propagate(): void
    {
        $scenario = $this->scenario()->givenEvents(new CourseCreated('c', 'Math', 1));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Course already exists');
        $scenario->whenSent(new CreateCourseCommand('c', 'Math', 1));
    }

    public function test_queue_assertions_require_an_in_memory_queue(): void
    {
        $step = $this->scenario()->whenSent(new CreateCourseCommand('c', 'Math', 1));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('InMemoryQueue');
        $step->thenQueued();
    }

    public function test_advancing_time_rejects_a_system_clock_before_draining(): void
    {
        $scenario = $this
            ->application([DecisionScenario::class])
            ->withBundle(new UnitOfWorkExtension(), new QueueExtension())
            ->withService(new SystemClock(), ClockInterface::class)
            ->withAlias('test.scenario', DecisionScenario::class)
            ->boot()
            ->get('test.scenario');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('StatickClock');
        $scenario->whenDrained(after: Duration::milliseconds(1));
    }

    private function scenario(RecordedCourseCreations $listener = new RecordedCourseCreations()): DecisionScenario
    {
        $storage = new InMemoryStorage();
        $database = new InMemoryRowDatabase();

        return $this
            ->application([
                CourseCreated::class,
                StudentSubscribed::class,
                CourseCapacityState::class,
                StudentSubscriptionState::class,
                CreateCourseCommand::class,
                SubscribeStudentToCourseCommand::class,
                InspectDecisionWithoutState::class,
                DecisionNotification::class,
                DecisionOrderState::class,
                InMemoryEventStore::class,
                DecisionScenario::class,
            ], database: $database)
            ->withBundle(new EventsExtension(), new EventSourcedStateExtension(), new UnitOfWorkExtension())
            ->withService($listener)
            ->withService($storage)
            ->withService(new InMemoryTransactionManager($storage, $database), TransactionManager::class)
            ->withAlias(EventStore::class, InMemoryEventStore::class)
            ->withAlias('test.scenario', DecisionScenario::class)
            ->boot()
            ->get('test.scenario');
    }
}

#[Event('course.closed')]
final readonly class CourseClosed
{
    public function __construct(
        #[DomainIdentifier('course')]
        public string $courseId,
        #[OccurredAt]
        public \DateTimeImmutable $closedAt,
    ) {}
}

final class RecordedCourseCreations
{
    /** @var list<?string> */
    public array $tenants = [];

    #[EventHandler]
    public function onCourseCreated(CourseCreated $event, MessageContext $context): void
    {
        $this->tenants[] = $context->get('tenant');
    }
}
