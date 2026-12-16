<?php

declare(strict_types=1);

namespace App\Faculty\State;

use App\Faculty\Event\StudentEnrolledInFaculty;
use App\Faculty\Event\StudentSubscribedToCourse;
use App\Faculty\Event\StudentUnsubscribedFromCourse;
use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\Attribute\EventSourcingHandler;

#[EventSourcedEntity(tags: ['student'])]
final class StudentState
{
    private bool $enrolled = false;

    /** @var array<string, true> */
    private array $subscribedCourseIds = [];

    public function isEnrolled(): bool
    {
        return $this->enrolled;
    }

    public function isSubscribedTo(string $courseId): bool
    {
        return isset($this->subscribedCourseIds[$courseId]);
    }

    public function subscriptionCount(): int
    {
        return count($this->subscribedCourseIds);
    }

    /**
     * @return list<string>
     */
    public function subscribedCourseIds(): array
    {
        $courseIds = array_keys($this->subscribedCourseIds);
        sort($courseIds);

        return $courseIds;
    }

    #[EventSourcingHandler]
    public function onStudentEnrolledInFaculty(StudentEnrolledInFaculty $event): void
    {
        $this->enrolled = true;
    }

    #[EventSourcingHandler]
    public function onStudentSubscribedToCourse(StudentSubscribedToCourse $event): void
    {
        $this->subscribedCourseIds[$event->courseId] = true;
    }

    #[EventSourcingHandler]
    public function onStudentUnsubscribedFromCourse(StudentUnsubscribedFromCourse $event): void
    {
        unset($this->subscribedCourseIds[$event->courseId]);
    }
}
