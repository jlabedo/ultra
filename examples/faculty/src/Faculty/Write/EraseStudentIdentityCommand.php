<?php

declare(strict_types=1);

namespace App\Faculty\Write;

use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\PersonalData\Erase;
use Ultra\PersonalData\Subject;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;

final readonly class EraseStudentIdentityCommand
{
    public function __construct(
        public string $studentId,
    ) {}

    #[SelfHandler]
    #[DecisionHandler]
    public function decide(): Erase
    {
        return new Erase(new Subject('student', $this->studentId), 'identity');
    }
}
