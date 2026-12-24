<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\LowSeatsAlertState;
use App\Concert\State\SeatAvailabilityState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

/**
 * The same rule as WarnLowSeats, through SeatAvailabilityState: only `capacity` and `seats_sold`
 * are observed, the columns the rule depends on.
 */
#[Command]
final readonly class WarnLowSeatsFromAvailability
{
    public function __construct(
        public string $concertId,
    ) {}

    #[Decision]
    public function decide(SeatAvailabilityState $seats): ?LowSeatsAlertState
    {
        return $seats->seatsLeft() <= WarnLowSeats::THRESHOLD
            ? new LowSeatsAlertState($this->concertId, $seats->seatsLeft())
            : null;
    }
}
