<?php

declare(strict_types=1);

namespace App\Concert\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

/**
 * A read view of the `concerts` row for decisions that only depend on the seat count. It maps
 * `capacity` and `seats_sold`, so a concurrent rename does not invalidate a decision using it,
 * while a concurrent sale or resize still does.
 */
#[State(tableId: 'concerts')]
final readonly class SeatAvailabilityState
{
    public function __construct(
        #[StateId]
        public string $concertId,
        public int $capacity,
        public int $seatsSold,
    ) {}

    public function seatsLeft(): int
    {
        return $this->capacity - $this->seatsSold;
    }
}
