<?php

declare(strict_types=1);

namespace Ultra\Coordination\MessageHandling;

use Ultra\Coordination\Lease\Activator;
use Ultra\MessageHandling\MediatorInterface;

final readonly class MessageHandlingReadModelActivator implements Activator
{
    public function __construct(
        private MediatorInterface $mediator,
    ) {}

    public function signalWorkAvailable(): void
    {
        $this->mediator->send(new WakeReadModelCoordinator());
    }
}
