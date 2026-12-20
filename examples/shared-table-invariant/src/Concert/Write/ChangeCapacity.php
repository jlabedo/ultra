<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\ConcertState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/**
 * The SAFE way to change the capacity: the decision reads the full ConcertState, so it can check the
 * invariant, and `seats_sold` becomes part of its flush condition.
 */
#[Command]
final readonly class ChangeCapacity
{
    public function __construct(
        public string $concertId,
        public int $capacity,
    ) {}

    #[Decision]
    public function decide(ConcertState $concert): ConcertState
    {
        if ($this->capacity < $concert->seatsSold) {
            throw new \DomainException(sprintf(
                'Capacity %d is below the %d seat(s) already sold.',
                $this->capacity,
                $concert->seatsSold,
            ));
        }

        return $concert->withCapacity($this->capacity);
    }
}
