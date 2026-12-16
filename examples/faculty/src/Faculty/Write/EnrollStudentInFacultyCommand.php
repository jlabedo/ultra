<?php

declare(strict_types=1);

namespace App\Faculty\Write;

use App\Faculty\Event\StudentEnrolledInFaculty;
use App\Faculty\State\StudentState;
use App\Faculty\StudentIdentity;
use App\Faculty\Support\FacultyIds;
use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\PersonalData\Record;
use Ultra\PersonalData\Subject;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;

final readonly class EnrollStudentInFacultyCommand
{
    public function __construct(
        public string $studentId,
        public string $firstName,
        public string $lastName,
    ) {}

    /**
     * @return array{Record<StudentIdentity>, StudentEnrolledInFaculty}
     */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(StudentState $student): array
    {
        if ($student->isEnrolled()) {
            throw new \InvalidArgumentException('Student already enrolled: ' . $this->studentId);
        }

        $identity = new Record(
            new Subject('student', $this->studentId),
            'identity',
            new StudentIdentity($this->firstName, $this->lastName),
        );

        return [$identity, new StudentEnrolledInFaculty(FacultyIds::DEFAULT, $this->studentId, $identity->reference)];
    }
}
