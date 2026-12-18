<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Command;

use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

#[Command]
readonly class CreateCourseCommand
{
    public function __construct(
        public string $courseId,
        public string $name,
        public int $maxCapacity,
    ) {}

    /**
     * @return list<CourseCreated>
     */
    #[Decision]
    public function decide(CourseCapacityState $course): array
    {
        if ($course->exists()) {
            throw new \InvalidArgumentException('Course already exists: ' . $this->courseId);
        }

        return [
            new CourseCreated($this->courseId, $this->name, $this->maxCapacity),
        ];
    }
}
