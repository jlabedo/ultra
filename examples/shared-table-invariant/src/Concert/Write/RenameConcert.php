<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\ConcertState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/** Marketing renames a concert. The name takes part in no rule about seats. */
#[Command]
final readonly class RenameConcert
{
    public function __construct(
        public string $concertId,
        public string $name,
    ) {}

    #[Decision]
    public function decide(ConcertState $concert): ConcertState
    {
        return new ConcertState($concert->concertId, $this->name, $concert->capacity, $concert->seatsSold);
    }
}
