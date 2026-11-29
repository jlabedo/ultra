<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

trait WithInMemoryTestSession
{
    #[Before(priority: PHP_INT_MAX)]
    protected function startUltraInMemoryTestSession(): void
    {
        InMemoryTestBundle::startStorage();
    }

    #[After(priority: PHP_INT_MIN)]
    protected function endUltraInMemoryTestSession(): void
    {
        InMemoryTestBundle::endStorage();
    }
}
