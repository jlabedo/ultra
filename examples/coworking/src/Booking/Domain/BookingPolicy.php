<?php

declare(strict_types=1);

namespace App\Booking\Domain;

use Ultra\StatefulMessageHandling\Violation;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainTime;

/**
 * Pure booking rules shared by every persistence flavor, so the flavors only differ in how state is loaded and saved.
 */
final class BookingPolicy
{
    public const int OPENING_HOUR = 8;
    public const int CLOSING_HOUR = 20;
    public const int GRID_MINUTES = 30;
    public const int MAX_MINUTES = 240;
    public const int MAX_DAYS_AHEAD = 90;
    public const int FREE_CANCELLATION_HOURS = 24;

    /**
     * @return list<Violation>
     */
    public static function slotViolations(Slot $slot, Instant $now): array
    {
        if (!$slot->end->isAfter($slot->start)) {
            return [new Violation('slot.invalid_range', 'A slot must end after it starts.')];
        }

        $start = $slot->start->in(Slot::TIMEZONE);
        $end = $slot->end->in(Slot::TIMEZONE);
        $violations = [];
        if (!self::onGrid($start->time()) || !self::onGrid($end->time())) {
            $violations[] = new Violation('slot.off_grid', sprintf(
                'Slots must start and end on a %d minutes grid.',
                self::GRID_MINUTES,
            ));
        }
        if (
            !$start->date()->equals($end->date())
            || $start->time()->isBefore(new PlainTime(self::OPENING_HOUR, 0))
            || $end->time()->isAfter(new PlainTime(self::CLOSING_HOUR, 0))
        ) {
            $violations[] = new Violation('slot.outside_opening_hours', sprintf(
                'Rooms are open from %d:00 to %d:00.',
                self::OPENING_HOUR,
                self::CLOSING_HOUR,
            ));
        }
        if ($slot->duration()->inMicroseconds() > Duration::minutes(self::MAX_MINUTES)->inMicroseconds()) {
            $violations[] = new Violation('slot.too_long', sprintf(
                'A booking cannot exceed %d minutes.',
                self::MAX_MINUTES,
            ));
        }
        if ($slot->start->isBefore($now)) {
            $violations[] = new Violation('slot.in_past', 'A slot cannot start in the past.');
        }
        if ($slot->start->isAfter($now->add(Duration::days(self::MAX_DAYS_AHEAD)))) {
            $violations[] = new Violation('slot.too_far_ahead', sprintf(
                'Bookings open %d days ahead.',
                self::MAX_DAYS_AHEAD,
            ));
        }

        return $violations;
    }

    public static function isRefundable(Slot $slot, Instant $now): bool
    {
        return !$now->add(Duration::hours(self::FREE_CANCELLATION_HOURS))->isAfter($slot->start);
    }

    public static function quotaExceeded(int $monthlyMinutes, int $usedMinutes, int $requestedMinutes): ?Violation
    {
        return ($usedMinutes + $requestedMinutes) > $monthlyMinutes
            ? new Violation('quota.exceeded', sprintf(
                'Company monthly quota of %d minutes would be exceeded.',
                $monthlyMinutes,
            ))
            : null;
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private static function onGrid(PlainTime $time): bool
    {
        return 0 === ($time->minute % self::GRID_MINUTES) && 0 === $time->second && 0 === $time->microsecond;
    }
}
