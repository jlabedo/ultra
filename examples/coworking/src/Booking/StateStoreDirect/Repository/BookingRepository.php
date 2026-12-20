<?php

declare(strict_types=1);

namespace App\Booking\StateStoreDirect\Repository;

use App\Booking\Domain\Slot;
use App\Booking\StateStoreDirect\Persistence\BookingSchema;
use App\Booking\StateStoreDirect\State\Booking;
use App\Booking\StateStoreDirect\State\Company;
use App\Booking\StateStoreDirect\State\Room;
use Doctrine\DBAL\Connection;
use Ultra\MappedTable\Attribute\DefineQueryGuard;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\StateStore\StateStore;
use Ultra\Time\PlainDate;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** Guarded queries read committed rows before affected writes are prepared. */
final readonly class BookingRepository
{
    public function __construct(
        private Connection $connection,
        private StateStore $states,
        #[DefineQueryGuard('company_usage', [
            new QueryGuardDependency(BookingSchema::BOOKINGS, 'company_id', ['charged', 'start_at', 'end_at']),
        ])]
        private QueryGuard $companyUsage,
        #[DefineQueryGuard('room_bookings', [
            new QueryGuardDependency(BookingSchema::BOOKINGS, 'room_id', ['status', 'start_at', 'end_at']),
        ])]
        private QueryGuard $roomBookings,
    ) {}

    public function emailTaken(string $email): bool
    {
        return false !== $this->connection->fetchOne('SELECT id FROM cw_direct_members WHERE email = ?', [$email]);
    }

    public function hasOverlap(Room $room, Slot $slot, ?string $ignoringBookingId = null): bool
    {
        $ids = $this->roomBookings->observe($room->id, fn(): array => $this->connection->fetchFirstColumn(
            'SELECT id FROM cw_direct_bookings WHERE room_id = ? AND status = ? AND start_at < ? AND end_at > ? AND id != ? ORDER BY id',
            [
                $room->id,
                Booking::CONFIRMED,
                (string) $slot->end,
                (string) $slot->start,
                $ignoringBookingId ?? '',
            ],
        ));
        return [] !== $ids;
    }

    public function usedMinutes(Company $company, string $month, ?string $ignoringBookingId = null): int
    {
        $range = Slot::forMonth($month);

        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(EXTRACT(EPOCH FROM (end_at - start_at)) / 60), 0) FROM cw_direct_bookings
             WHERE company_id = ? AND charged AND start_at >= ? AND start_at < ? AND id != ?',
            [$company->id, (string) $range->start, (string) $range->end, $ignoringBookingId ?? ''],
        );
    }

    public function observeUsedMinutes(Company $company, string $month, ?string $ignoringBookingId = null): int
    {
        return $this->companyUsage->observe($company->id, fn(): int => $this->usedMinutes(
            $company,
            $month,
            $ignoringBookingId,
        ));
    }

    /** @return list<string> */
    public function bookingIdsOnDay(Room $room, PlainDate $day): array
    {
        $range = Slot::forDay($day);

        return $this->connection->fetchFirstColumn('SELECT id FROM cw_direct_bookings WHERE room_id = ? AND status = ? AND start_at >= ? AND start_at < ? ORDER BY id', [
            $room->id,
            Booking::CONFIRMED,
            (string) $range->start,
            (string) $range->end,
        ]);
    }

    /** @return list<Booking> */
    public function observeConfirmedOnDay(Room $room, PlainDate $day): array
    {
        $ids = $this->roomBookings->observe($room->id, fn(): array => $this->bookingIdsOnDay($room, $day));

        return array_map(
            static fn(?Booking $booking): Booking => $booking ?? throw new ConcurrencyException(
                'A confirmed booking disappeared while preparing room closure.',
            ),
            $this->states->observeMany(Booking::class, $ids)->await(),
        );
    }
}
