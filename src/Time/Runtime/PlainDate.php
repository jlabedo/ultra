<?php

declare(strict_types=1);

namespace Ultra\Time;

/** A Gregorian calendar date without a time or timezone. */
final readonly class PlainDate
{
    use TemporalComparison;

    public function __construct(
        public int $year,
        public int $month,
        public int $day,
    ) {
        if ($year > 9999 || !checkdate($month, $day, $year)) {
            throw new \InvalidArgumentException('Invalid calendar date.');
        }
    }

    public static function parse(string $value): self
    {
        $parts = [];
        if (1 !== preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)) {
            throw new \InvalidArgumentException('Expected an ISO date (YYYY-MM-DD).');
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function toPlainDateTime(PlainTime $time = new PlainTime(0, 0)): PlainDateTime
    {
        return new PlainDateTime($this, $time);
    }

    public function at(PlainTime $time, string|\DateTimeZone $timezone): ZonedDateTime
    {
        return ZonedDateTime::fromLocal($this, $time, $timezone);
    }

    public function addDays(int $days): self
    {
        $date = new \DateTimeImmutable((string) $this, new \DateTimeZone('UTC'));

        return self::parse($date->modify(sprintf('%+d days', $days))->format('Y-m-d'));
    }

    public function compareTo(self $other): int
    {
        return [$this->year, $this->month, $this->day] <=> [$other->year, $other->month, $other->day];
    }

    public function __toString(): string
    {
        return sprintf('%04d-%02d-%02d', $this->year, $this->month, $this->day);
    }
}
