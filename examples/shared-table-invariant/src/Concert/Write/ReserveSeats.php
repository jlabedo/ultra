<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\ConcertState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/** Box office: sells seats through the full ConcertState and enforces `seats_sold <= capacity`. */
#[Command]
final readonly class ReserveSeats
{
    public function __construct(
        public string $concertId,
        public int $seats,
    ) {}

    #[Decision]
    public function decide(ConcertState $concert): ConcertState
    {
        if ($this->seats <= 0) {
            throw new \InvalidArgumentException('Reserve at least one seat.');
        }
        if ($this->seats > $concert->seatsLeft()) {
            throw new \DomainException(sprintf(
                'Only %d seat(s) left for "%s".',
                $concert->seatsLeft(),
                $concert->name,
            ));
        }

        return $concert->withSeatsSold($concert->seatsSold + $this->seats);
    }
}
