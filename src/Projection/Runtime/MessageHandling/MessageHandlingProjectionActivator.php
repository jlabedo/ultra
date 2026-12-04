<?php

declare(strict_types=1);

namespace Ultra\Projection\MessageHandling;

use Ultra\Coordination\Lease\Activator;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\Projection\Coordination\ProjectionActivatorInterface;

final readonly class MessageHandlingProjectionActivator implements ProjectionActivatorInterface
{
    public function __construct(
        private MediatorInterface $mediator,
        private string $workerIdPrefix = 'projection',
        private ?Activator $readModelActivator = null,
    ) {}

    public function signalWorkAvailable(): void
    {
        if (null !== $this->readModelActivator) {
            $this->readModelActivator->signalWorkAvailable();

            return;
        }

        $this->mediator->send(new WakeProjectionCoordinator($this->workerId()));
    }

    public function activateWorker(string $projectionId, int $bucketFrom, string $workerId): void
    {
        $this->mediator->send(new RunProjectionSegment($projectionId, $bucketFrom, $workerId));
    }

    private function workerId(): string
    {
        $hostname = gethostname();

        return sprintf('%s-%s-%s', $this->workerIdPrefix, false === $hostname ? 'host' : $hostname, getmypid());
    }
}
