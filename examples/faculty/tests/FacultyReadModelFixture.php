<?php

declare(strict_types=1);

namespace App\Tests;

use App\Faculty\Read\FacultyReadModelProjection;
use App\Faculty\Read\FacultyReadModelState;
use Ultra\InMemory\InMemoryStorage;

/** Faculty owns this read model and keeps its data across requests in the HTTP suite. */
final class FacultyReadModelFixture
{
    public static function projection(InMemoryStorage $storage): FacultyReadModelProjection
    {
        $state = $storage->getOrCreate(FacultyReadModelState::class, static fn() => new FacultyReadModelState());

        return new FacultyReadModelProjection($state);
    }
}
