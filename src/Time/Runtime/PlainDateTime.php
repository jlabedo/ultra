<?php

declare(strict_types=1);

namespace Ultra\Time;

/** A Gregorian date and wall-clock time without a timezone or offset. */
final readonly class PlainDateTime
{
    use TemporalComparison;

    public function __construct(
        public PlainDate $date,
        public PlainTime $time = new PlainTime(0, 0),
    ) {}

    public static function parse(string $value): self
    {
        // Numeric offsets and zone annotations leave the wall fields unchanged. Z denotes an instant.
        $date = '(\d{4}-\d{2}-\d{2})';
        $time = '(\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?)';
        $offset = '[+-](?:[01]\d|2[0-3])(?::[0-5]\d(?::[0-5]\d)?|[0-5]\d(?:[0-5]\d)?)?';
        $zone = '\[(?:[A-Za-z._][A-Za-z0-9._+-]*(?:/[A-Za-z._][A-Za-z0-9._+-]*)*|' . $offset . ')\]';
        $parts = [];
        if (1 !== preg_match("~\\A{$date}(?:[Tt ]{$time}(?:{$offset})?)?(?:{$zone})?\\z~", $value, $parts)) {
            throw new \InvalidArgumentException('Expected an ISO local date and time.');
        }

        return new self(PlainDate::parse($parts[1]), PlainTime::parse($parts[2] ?? '00:00'));
    }

    public static function fromDateTime(\DateTimeInterface $value): self
    {
        return self::parse($value->format('Y-m-d H:i:s.u'));
    }

    public function toZonedDateTime(
        string|\DateTimeZone $timezone,
        string $disambiguation = 'compatible',
    ): ZonedDateTime {
        return ZonedDateTime::fromLocal($this->date, $this->time, $timezone, $disambiguation);
    }

    public function addDays(int $days): self
    {
        return new self($this->date->addDays($days), $this->time);
    }

    public function add(Duration $duration): self
    {
        return self::fromDateTime($this->wallClock()->add($duration)->toDateTimeImmutable());
    }

    public function until(self $other): Duration
    {
        return $this->wallClock()->until($other->wallClock());
    }

    public function compareTo(self $other): int
    {
        $dateOrder = $this->date->compareTo($other->date);

        return 0 === $dateOrder ? $this->time->compareTo($other->time) : $dateOrder;
    }

    public function __toString(): string
    {
        return "{$this->date}T{$this->time}";
    }

    /** Use a uniform 24-hour day for arithmetic, independent of timezone transitions. */
    private function wallClock(): Instant
    {
        return Instant::fromDateTime(new \DateTimeImmutable("{$this}Z"));
    }
}
