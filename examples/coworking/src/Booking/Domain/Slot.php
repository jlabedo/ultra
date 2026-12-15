<?php

declare(strict_types=1);

namespace App\Booking\Domain;

use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainTime;

/** A half-open [start, end) range. The booking calendar uses UTC. */
final readonly class Slot
{
    public const string TIMEZONE = 'UTC';

    public function __construct(
        public Instant $start,
        public Instant $end,
    ) {}

    public static function of(string $start, string $end): self
    {
        return new self(self::parse($start), self::parse($end));
    }

    public static function forDay(PlainDate $day): self
    {
        $start = $day->at(new PlainTime(0, 0), self::TIMEZONE);

        return new self($start->toInstant(), $start->addDays(1)->toInstant());
    }

    public static function forMonth(string $month): self
    {
        $first = PlainDate::parse($month . '-01');
        $next = 12 === $first->month
            ? new PlainDate($first->year + 1, 1, 1)
            : new PlainDate($first->year, $first->month + 1, 1);
        $midnight = new PlainTime(0, 0);

        return new self(
            $first->at($midnight, self::TIMEZONE)->toInstant(),
            $next->at($midnight, self::TIMEZONE)->toInstant(),
        );
    }

    public function duration(): Duration
    {
        return $this->start->until($this->end);
    }

    public function minutes(): int
    {
        return intdiv($this->duration()->inMicroseconds(), Duration::minutes(1)->inMicroseconds());
    }

    public function overlaps(self $other): bool
    {
        return $this->start->isBefore($other->end) && $other->start->isBefore($this->end);
    }

    public function day(): PlainDate
    {
        return $this->start->in(self::TIMEZONE)->date();
    }

    public function month(): string
    {
        $day = $this->day();

        return sprintf('%04d-%02d', $day->year, $day->month);
    }

    public function shiftedByWeeks(int $weeks): self
    {
        $shift = Duration::days(7 * $weeks);

        return new self($this->start->add($shift), $this->end->add($shift));
    }

    private static function parse(string $value): Instant
    {
        // A date and time without an offset refer to the booking calendar.
        if (1 === preg_match('/\A(\d{4}-\d{2}-\d{2})[T ]([\d:.]+)\z/', $value, $parts)) {
            return PlainDate::parse($parts[1])->at(PlainTime::parse($parts[2]), self::TIMEZONE)->toInstant();
        }

        return Instant::parse($value);
    }
}
