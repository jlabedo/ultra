<?php

declare(strict_types=1);

namespace App\Faculty\Read;

use App\Faculty\StudentIdentity;
use Ultra\PersonalData\Reference;

final class FacultyReadModelState
{
    /** @var array<string, array{name: string, capacity: int, subscribedStudents: int}> */
    public array $courses = [];

    /** @var array<string, array{identity: Reference<StudentIdentity>, subscribedCourseIds: array<string, true>}> */
    public array $students = [];
}
