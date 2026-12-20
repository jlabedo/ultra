<?php

declare(strict_types=1);

namespace App\Concert\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

/**
 * The box office view of a concert: it maps every column, including both sides of the
 * `seats_sold <= capacity` invariant. A decision using it observes both, so a concurrent change
 * to either one fails its flush.
 */
#[State(tableId: 'concerts')]
final readonly class ConcertState
{
    public function __construct(
        #[StateId]
        public string $concertId,
        public string $name,
        public int $capacity,
        public int $seatsSold,
    ) {}

    public function seatsLeft(): int
    {
        return $this->capacity - $this->seatsSold;
    }

    public function withSeatsSold(int $seatsSold): self
    {
        return new self($this->concertId, $this->name, $this->capacity, $seatsSold);
    }

    public function withCapacity(int $capacity): self
    {
        return new self($this->concertId, $this->name, $capacity, $this->seatsSold);
    }
}
