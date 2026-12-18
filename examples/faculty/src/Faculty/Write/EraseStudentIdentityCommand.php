<?php

declare(strict_types=1);

namespace App\Faculty\Write;

use Ultra\Messages\Attribute\Command;
use Ultra\PersonalData\Erase;
use Ultra\PersonalData\Subject;
use Ultra\StatefulMessageHandling\Attribute\Decision;

#[Command]
final readonly class EraseStudentIdentityCommand
{
    public function __construct(
        public string $studentId,
    ) {}

    #[Decision]
    public function decide(): Erase
    {
        return new Erase(new Subject('student', $this->studentId), 'identity');
    }
}
