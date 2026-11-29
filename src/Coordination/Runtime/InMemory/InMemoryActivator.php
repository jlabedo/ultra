<?php

declare(strict_types=1);

namespace Ultra\Coordination\InMemory;

use Ultra\Coordination\Lease\Activator;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;

final class InMemoryActivator implements Activator
{
    /** @var InMemoryArray<array{signals: int}> */
    private readonly InMemoryArray $state;

    public function __construct(?InMemoryStorage $storage = null)
    {
        /** @var array{signals: int} $values */
        $values = ['signals' => 0];
        $this->state = $storage?->array(self::class, $values) ?? new InMemoryArray($values);
    }

    public function signalWorkAvailable(): void
    {
        ++$this->state->values['signals'];
    }

    public function workSignals(): int
    {
        return $this->state->values['signals'];
    }
}
