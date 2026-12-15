<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\Event;

use App\Booking\Domain\BookingIds;
use App\Booking\Domain\Slot;
use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\Event;
use Ultra\Time\Instant;

#[Event('coworking.booking_cancelled')]
final class BookingCancelled
{
    public const string BY_MEMBER = 'member';
    public const string ROOM_CLOSED = 'room_closed';

    #[DomainIdentifier('roomDay')]
    public string $roomDayId {
        get => BookingIds::roomDay($this->roomId, $this->slot()->day());
    }

    #[DomainIdentifier('companyMonth')]
    public string $companyMonthId {
        get => BookingIds::companyMonth($this->companyId, $this->slot()->month());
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
        public readonly bool $refunded,
        public readonly string $reason,
    ) {}

    public function slot(): Slot
    {
        return new Slot($this->start, $this->end);
    }
}
