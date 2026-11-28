<?php

declare(strict_types=1);

namespace App\Tests;

use App\Faculty\Read\FacultyReadModelProjection;
use Ultra\Testing\InMemory\InMemoryTestSession;

/** Faculty owns this read model and keeps its data across requests in the HTTP suite. */
final class FacultyReadModelFixture
{
    public static function projection(InMemoryTestSession $session): FacultyReadModelProjection
    {
        return $session->getOrCreate(
            FacultyReadModelProjection::class,
            static fn() => new FacultyReadModelProjection(),
        );
    }
}
