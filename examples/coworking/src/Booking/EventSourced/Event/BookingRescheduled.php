<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\Event;

use App\Booking\Domain\BookingIds;
use App\Booking\Domain\Slot;
use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\Event;
use Ultra\Time\Instant;

/**
 * Moves a booking to a new slot, possibly in another room, day or month.
 *
 * Tags are single-valued, so the boundaries it leaves are tagged under previous* names; the room-day and
 * company-month states load them through tag aliases.
 */
#[Event('coworking.booking_rescheduled')]
final class BookingRescheduled
{
    #[DomainIdentifier('roomDay')]
    public string $roomDayId {
        get => BookingIds::roomDay($this->roomId, $this->slot()->day());
    }

    #[DomainIdentifier('previousRoomDay')]
    public string $previousRoomDayId {
        get => BookingIds::roomDay($this->previousRoomId, $this->previousSlot()->day());
    }

    #[DomainIdentifier('companyMonth')]
    public string $companyMonthId {
        get => BookingIds::companyMonth($this->companyId, $this->slot()->month());
    }

    #[DomainIdentifier('previousCompanyMonth')]
    public string $previousCompanyMonthId {
        get => BookingIds::companyMonth($this->companyId, $this->previousSlot()->month());
    }

    public function __construct(
        #[DomainIdentifier('booking')]
        public readonly string $bookingId,
        #[DomainIdentifier('room')]
        public readonly string $roomId,
        #[DomainIdentifier('member')]
        public readonly string $memberId,
        #[DomainIdentifier('company')]
        public readonly string $companyId,
        public readonly Instant $start,
        public readonly Instant $end,
        public readonly string $previousRoomId,
        public readonly Instant $previousStart,
        public readonly Instant $previousEnd,
    ) {}

    public function slot(): Slot
    {
        return new Slot($this->start, $this->end);
    }

    private function previousSlot(): Slot
    {
        return new Slot($this->previousStart, $this->previousEnd);
    }
}
