<?php

declare(strict_types=1);

namespace Ultra\Mediator_Example\OrderProcessing\EventHandler;

use Ultra\Mediator_Example\OrderProcessing\Domain\OrderPlaced;
use Ultra\Mediator_Example\OrderProcessing\Infrastructure\PublishedEvents;
use Ultra\MessageHandling\Attribute\Handles;

final class RecordOrderPlaced
{
    public function __construct(
        private readonly PublishedEvents $publishedEvents,
    ) {}

    #[Handles]
    public function record(OrderPlaced $event): void
    {
        $this->publishedEvents->record($event);
    }
}
