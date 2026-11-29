<?php

declare(strict_types=1);

namespace App\Faculty\Read;

use App\Faculty\Event\CourseCapacityChanged;
use App\Faculty\Event\CourseCreated;
use App\Faculty\Event\StudentEnrolledInFaculty;
use App\Faculty\Event\StudentSubscribedToCourse;
use App\Faculty\Event\StudentUnsubscribedFromCourse;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\Attribute\ProjectionResetter;

#[Projection(name: 'faculty_read_model', partitionBy: 'faculty')]
final class FacultyReadModelProjection
{
    public function __construct(
        private readonly FacultyReadModelState $state = new FacultyReadModelState(),
    ) {}

    public function course(string $courseId): ?CourseStatsView
    {
        $course = $this->state->courses[$courseId] ?? null;
        if (null === $course) {
            return null;
        }

        return new CourseStatsView($courseId, $course['name'], $course['capacity'], $course['subscribedStudents']);
    }

    public function overview(): FacultyOverviewView
    {
        return new FacultyOverviewView($this->courses(), $this->students());
    }

    /**
     * @return list<CourseStatsView>
     */
    public function courses(): array
    {
        $courses = $this->state->courses;
        ksort($courses);

        $views = [];
        foreach ($courses as $courseId => $course) {
            $views[] = new CourseStatsView(
                $courseId,
                $course['name'],
                $course['capacity'],
                $course['subscribedStudents'],
            );
        }

        return $views;
    }

    public function student(string $studentId): ?StudentProfileView
    {
        $student = $this->state->students[$studentId] ?? null;
        if (null === $student) {
            return null;
        }

        $subscriptions = array_keys($student['subscribedCourseIds']);
        sort($subscriptions);

        return new StudentProfileView($studentId, $student['firstName'], $student['lastName'], $subscriptions);
    }

    /**
     * @return list<StudentProfileView>
     */
    public function students(): array
    {
        $students = $this->state->students;
        ksort($students);

        $views = [];
        foreach ($students as $studentId => $student) {
            $subscriptions = array_keys($student['subscribedCourseIds']);
            sort($subscriptions);

            $views[] = new StudentProfileView($studentId, $student['firstName'], $student['lastName'], $subscriptions);
        }

        return $views;
    }

    #[ProjectionResetter]
    public function reset(): void
    {
        $this->state->courses = [];
        $this->state->students = [];
    }

    #[ProjectionHandler]
    public function onCourseCreated(CourseCreated $event): void
    {
        $this->state->courses[$event->courseId] = [
            'name' => $event->name,
            'capacity' => $event->capacity,
            'subscribedStudents' => 0,
        ];
    }

    #[ProjectionHandler]
    public function onCourseCapacityChanged(CourseCapacityChanged $event): void
    {
        if (!isset($this->state->courses[$event->courseId])) {
            return;
        }

        $this->state->courses[$event->courseId]['capacity'] = $event->capacity;
    }

    #[ProjectionHandler]
    public function onStudentEnrolledInFaculty(StudentEnrolledInFaculty $event): void
    {
        $this->state->students[$event->studentId] = [
            'firstName' => $event->firstName,
            'lastName' => $event->lastName,
            'subscribedCourseIds' => $this->state->students[$event->studentId]['subscribedCourseIds'] ?? [],
        ];
    }

    #[ProjectionHandler]
    public function onStudentSubscribedToCourse(StudentSubscribedToCourse $event): void
    {
        if (isset($this->state->courses[$event->courseId])) {
            ++$this->state->courses[$event->courseId]['subscribedStudents'];
        }

        if (!isset($this->state->students[$event->studentId])) {
            return;
        }

        $this->state->students[$event->studentId]['subscribedCourseIds'][$event->courseId] = true;
    }

    #[ProjectionHandler]
    public function onStudentUnsubscribedFromCourse(StudentUnsubscribedFromCourse $event): void
    {
        if (isset($this->state->courses[$event->courseId])) {
            $this->state->courses[$event->courseId]['subscribedStudents'] = max(
                0,
                $this->state->courses[$event->courseId]['subscribedStudents'] - 1,
            );
        }

        if (!isset($this->state->students[$event->studentId])) {
            return;
        }

        unset($this->state->students[$event->studentId]['subscribedCourseIds'][$event->courseId]);
    }
}
