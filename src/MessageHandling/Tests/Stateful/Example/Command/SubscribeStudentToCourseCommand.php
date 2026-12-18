<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Command;

use Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventSourcedState\Tests\Example\State\StudentSubscriptionState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StatefulMessageHandling\Violation;

#[Command]
readonly class SubscribeStudentToCourseCommand
{
    public function __construct(
        public string $courseId,
        public string $studentId,
    ) {}

    /**
     * @return list<StudentSubscribed>
     */
    #[Decision]
    public function decide(CourseCapacityState $course, StudentSubscriptionState $student): array
    {
        $violations = array_values(array_filter([
            !$course->exists() ? new Violation('course.not_found', 'Course does not exist') : null,
            $course->isFull() ? new Violation('course.full', 'Course has reached maximum capacity') : null,
            $student->isSubscribedTo($this->courseId)
                ? new Violation('student.already_subscribed', 'Student is already subscribed')
                : null,
        ]));

        if ([] !== $violations) {
            throw new InvariantViolation($violations);
        }

        return [
            new StudentSubscribed($this->courseId, $this->studentId),
        ];
    }
}
