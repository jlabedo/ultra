<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\CapacityState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/**
 * The UNSAFE way: a "venue settings" decision written against the narrow CapacityState.
 * It looks harmless, but it never sees `seats_sold`, so it cannot protect `seats_sold <= capacity`.
 */
#[Command]
final readonly class ResizeVenue
{
    public function __construct(
        public string $concertId,
        public int $capacity,
    ) {}

    #[Decision]
    public function decide(CapacityState $venue): CapacityState
    {
        if ($this->capacity <= 0) {
            throw new \InvalidArgumentException('Capacity must be positive.');
        }

        return $venue->withCapacity($this->capacity);
    }
}
