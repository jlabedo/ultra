<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventSourcedState\Tests\Example\State\StudentSubscriptionState;
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Testing\Decision;
use Ultra\StatefulMessageHandling\Tests\Example\Command\CreateCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Example\Command\SubscribeStudentToCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Example\Command\UnsubscribeStudentFromCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ExpireReservation;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\PaymentReceived;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentProgress;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentSaga;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipOrder;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\StockReserved;
use Ultra\Time\Duration;

final class IsolatedDecisionTest extends TestCase
{
    public function test_a_reservation_returns_progress_and_a_scheduled_command_without_a_queue(): void
    {
        $saga = new ShipmentSaga();

        Decision::given(null)
            ->when($saga->onStockReserved(...), new StockReserved('a'))
            ->then(
                new ShipmentProgress('a', paid: false, stockReserved: true),
                new Send(new ExpireReservation('a'), AsyncDispatch::delayedBy(Duration::minutes(30))->asContext()),
            );
    }

    public function test_the_same_reservation_can_be_used_to_test_alternative_next_messages(): void
    {
        $saga = new ShipmentSaga();
        $reserved = Decision::given(new ShipmentProgress('a', paid: false, stockReserved: true));

        $reserved->when($saga->onPaymentReceived(...), new PaymentReceived('a'))->then(
            new ShipmentProgress('a', true, true),
            new Send(new ShipOrder('a')),
        );
        $reserved
            ->when($saga->expire(...), new ExpireReservation('a'))
            ->then(new ShipmentProgress('a', false, false, expired: true));
        $reserved->when($saga->onStockReserved(...), new StockReserved('a'))->thenNothing();
    }

    public function test_an_obsolete_deadline_returns_null(): void
    {
        $saga = new ShipmentSaga();

        Decision::given(new ShipmentProgress('a', true, true))
            ->when($saga->expire(...), new ExpireReservation('a'))
            ->thenNothing();
    }

    public function test_a_self_handler_receives_the_given_states_and_returns_an_event(): void
    {
        $course = new CourseCapacityState();
        $course->onCourseCreated(new CourseCreated('c', 'Math', 1));
        $command = new SubscribeStudentToCourseCommand('c', 's');

        Decision::given($course, new StudentSubscriptionState())
            ->when($command->decide(...))
            ->then(new StudentSubscribed('c', 's'));
    }

    public function test_a_rejected_decision_reports_all_violation_codes_in_order(): void
    {
        $course = new CourseCapacityState();
        $course->onCourseCreated(new CourseCreated('c', 'Math', 1));
        $student = new StudentSubscriptionState();
        $subscription = new StudentSubscribed('c', 's');
        $course->onStudentSubscribed($subscription);
        $student->onStudentSubscribed($subscription);
        $command = new SubscribeStudentToCourseCommand('c', 's');

        Decision::given(student: $student, course: $course)
            ->when($command->decide(...))
            ->thenViolates('course.full', 'student.already_subscribed');
    }

    public function test_other_exceptions_propagate_during_the_call(): void
    {
        $course = new CourseCapacityState();
        $course->onCourseCreated(new CourseCreated('c', 'Math', 1));
        $command = new CreateCourseCommand('c', 'Math', 1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Course already exists');
        Decision::given($course)->when($command->decide(...));
    }

    /** @return iterable<string, array{list<object>}> */
    public static function incorrectEffects(): iterable
    {
        $progress = new ShipmentProgress('a', false, true);
        $command = new ExpireReservation('a');
        $deadline = new Send($command, AsyncDispatch::delayedBy(Duration::minutes(30))->asContext());
        yield 'missing command' => [[$progress]];
        yield 'wrong order' => [[$deadline, $progress]];
        yield 'duplicate command' => [[$progress, $deadline, $deadline]];
        yield 'wrong delay' => [[
            $progress,
            new Send($command, AsyncDispatch::delayedBy(Duration::minutes(5))->asContext()),
        ]];
    }

    #[DataProvider('incorrectEffects')]
    public function test_the_entire_ordered_result_including_send_context_is_compared(array $expected): void
    {
        $saga = new ShipmentSaga();
        $result = Decision::given(null)->when($saga->onStockReserved(...), new StockReserved('a'));

        $this->expectException(AssertionFailedError::class);
        $result->then(...$expected);
    }

    public function test_a_rejection_is_distinct_from_a_successful_decision_with_no_effects(): void
    {
        $command = new SubscribeStudentToCourseCommand('c', 's');
        $result = Decision::given(new CourseCapacityState(), new StudentSubscriptionState())->when(
            $command->decide(...),
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('course.not_found');
        $result->thenNothing();
    }

    public function test_a_successful_decision_cannot_satisfy_an_expected_violation(): void
    {
        $command = new CreateCourseCommand('c', 'Math', 1);
        $result = Decision::given(new CourseCapacityState())->when($command->decide(...));

        $this->expectException(AssertionFailedError::class);
        $result->thenViolates('course.full');
    }

    public function test_a_partial_list_of_violation_codes_fails(): void
    {
        $command = new UnsubscribeStudentFromCourseCommand('c', 's');
        $result = Decision::given(new CourseCapacityState(), new StudentSubscriptionState())->when(
            $command->decide(...),
        );

        $this->expectException(AssertionFailedError::class);
        $result->thenViolates('course.not_found');
    }

    public function test_assertions_do_not_repeat_the_handler_call(): void
    {
        $calls = 0;
        $result = Decision::given()->when(static function () use (&$calls): void {
            ++$calls;
        });

        static::assertSame(1, $calls);
        $result->thenNothing();
        $result->thenNothing();
        static::assertSame(1, $calls);
    }
}
