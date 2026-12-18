<?php

declare(strict_types=1);

namespace App\Faculty\Automation\AllCoursesFullyBookedNotifier;

use App\Faculty\Event\CourseCapacityChanged;
use App\Faculty\Event\CourseCreated;
use App\Faculty\Event\StudentSubscribedToCourse;
use App\Faculty\Event\StudentUnsubscribedFromCourse;
use App\Faculty\Write\SendAllCoursesFullyBookedNotificationCommand;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\MediatorInterface;

final readonly class WhenCourseAvailabilityChangesThenMaybeSendNotification
{
    public function __construct(
        private MediatorInterface $mediator,
    ) {}

    #[Handles]
    public function onCourseCreated(CourseCreated $event): void
    {
        $this->maybeSendNotification();
    }

    #[Handles]
    public function onCourseCapacityChanged(CourseCapacityChanged $event): void
    {
        $this->maybeSendNotification();
    }

    #[Handles]
    public function onStudentSubscribed(StudentSubscribedToCourse $event): void
    {
        $this->maybeSendNotification();
    }

    #[Handles]
    public function onStudentUnsubscribed(StudentUnsubscribedFromCourse $event): void
    {
        $this->maybeSendNotification();
    }

    private function maybeSendNotification(): void
    {
        $this->mediator->send(new SendAllCoursesFullyBookedNotificationCommand());
    }
}
