<?php

declare(strict_types=1);

namespace Ultra\Coordination\InMemory;

use Ultra\Coordination\Lease\Activator;

final class InMemoryActivator implements Activator
{
    private int $workSignals = 0;

    /** @return \Closure(): void */
    public function snapshot(): \Closure
    {
        $workSignals = $this->workSignals;

        return function () use ($workSignals): void {
            $this->workSignals = $workSignals;
        };
    }

    public function signalWorkAvailable(): void
    {
        ++$this->workSignals;
    }

    public function workSignals(): int
    {
        return $this->workSignals;
    }
}
