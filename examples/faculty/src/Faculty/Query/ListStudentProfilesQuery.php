<?php

declare(strict_types=1);

namespace App\Faculty\Query;

use App\Faculty\Read\FacultyReadModelProjection;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Query;

#[Query]
final readonly class ListStudentProfilesQuery
{
    #[Handles]
    public function handle(FacultyReadModelProjection $readModel): array
    {
        return $readModel->students();
    }
}
