<?php

declare(strict_types=1);

namespace App\Concert\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

/** One alert per concert, written by the low seats decisions to another table. */
#[State(tableId: 'low_seats_alerts')]
final readonly class LowSeatsAlertState
{
    public function __construct(
        #[StateId]
        public string $concertId,
        public int $seatsLeft,
    ) {}
}
