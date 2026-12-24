<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\ConcertState;
use App\Concert\State\LowSeatsAlertState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/**
 * Reads the concert without writing it. It uses the full ConcertState, so `name` is observed too:
 * a concurrent rename fails its flush although the alert does not depend on the name.
 */
#[Command]
final readonly class WarnLowSeats
{
    public const int THRESHOLD = 2;

    public function __construct(
        public string $concertId,
    ) {}

    #[Decision]
    public function decide(ConcertState $concert): ?LowSeatsAlertState
    {
        return $concert->seatsLeft() <= self::THRESHOLD
            ? new LowSeatsAlertState($this->concertId, $concert->seatsLeft())
            : null;
    }
}
