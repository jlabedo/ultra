<?php

declare(strict_types=1);

namespace App\Faculty\Query;

use App\Faculty\Read\FacultyReadModelProjection;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Query;

#[Query]
final readonly class GetStudentProfileByIdQuery
{
    public function __construct(
        public string $studentId,
    ) {}

    #[Handles]
    public function handle(FacultyReadModelProjection $readModel): mixed
    {
        return $readModel->student($this->studentId);
    }
}
