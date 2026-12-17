<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\Event;

final readonly class ProjectionEvent
{
    public function __construct(
        public Event $envelope,
        public int $sequence,
    ) {
        if ($sequence < 1) {
            throw new \InvalidArgumentException('A persisted event requires a positive journal sequence.');
        }
    }
}
