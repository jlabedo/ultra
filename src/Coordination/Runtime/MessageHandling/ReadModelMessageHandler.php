<?php

declare(strict_types=1);

namespace Ultra\Coordination\MessageHandling;

use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;

final readonly class ReadModelMessageHandler
{
    public function __construct(
        private ReadModelCoordinator $coordinator,
    ) {}

    #[Handles]
    #[Asynchronous]
    public function handleWakeReadModelCoordinator(WakeReadModelCoordinator $message): void
    {
        $hostname = gethostname();
        $this->coordinator->run('read-model-' . (false === $hostname ? 'host' : $hostname) . '-' . (string) getmypid());
    }
}
