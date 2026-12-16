<?php

declare(strict_types=1);

namespace App\Faculty\Write;

use App\Faculty\Event\StudentEnrolledInFaculty;
use App\Faculty\State\StudentState;
use App\Faculty\Support\FacultyIds;
use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\PersonalData\PersonalData;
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
     * @return list<StudentEnrolledInFaculty>
     */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(StudentState $student, PersonalData $data): array
    {
        if ($student->isEnrolled()) {
            throw new \InvalidArgumentException('Student already enrolled: ' . $this->studentId);
        }

        if ('' === trim($this->firstName) || '' === trim($this->lastName)) {
            throw new \InvalidArgumentException('Student first and last name are required.');
        }

        $identity = $data->record(new Subject('student', $this->studentId), 'identity', [
            'firstName' => trim($this->firstName),
            'lastName' => trim($this->lastName),
        ]);

        return [new StudentEnrolledInFaculty(FacultyIds::DEFAULT, $this->studentId, $identity)];
    }
}
