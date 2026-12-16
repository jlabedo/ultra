<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Command;

use Ultra\EventSourcedState\Tests\Example\Event\StudentUnsubscribed;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventSourcedState\Tests\Example\State\StudentSubscriptionState;
use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StatefulMessageHandling\Violation;

readonly class UnsubscribeStudentFromCourseCommand
{
    public function __construct(
        public string $courseId,
        public string $studentId,
    ) {}

    /**
     * @return list<StudentUnsubscribed>
     */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(CourseCapacityState $course, StudentSubscriptionState $student): array
    {
        $violations = array_values(array_filter([
            !$course->exists() ? new Violation('course.not_found', 'Course does not exist') : null,
            !$student->isSubscribedTo($this->courseId)
                ? new Violation('student.not_subscribed', 'Student is not subscribed to this course')
                : null,
        ]));

        if ([] !== $violations) {
            throw new InvariantViolation($violations);
        }

        return [
            new StudentUnsubscribed($this->courseId, $this->studentId),
        ];
    }
}
