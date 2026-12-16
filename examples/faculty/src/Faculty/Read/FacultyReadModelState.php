<?php

declare(strict_types=1);

namespace App\Faculty\Read;

final class FacultyReadModelState
{
    /** @var array<string, array{name: string, capacity: int, subscribedStudents: int}> */
    public array $courses = [];

    /** @var array<string, array{identity: \Ultra\PersonalData\Reference, subscribedCourseIds: array<string, true>}> */
    public array $students = [];
}
