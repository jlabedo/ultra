<?php

declare(strict_types=1);

namespace Ultra\Time;

/** A point on the timeline measured in microseconds since 1970-01-01T00:00:00Z. */
final readonly class Instant
{
    use TemporalComparison;

    private const int MICROSECONDS_PER_SECOND = 1_000_000;
    private const int MIN_EPOCH_MICROSECONDS = -62_135_596_800_000_000; // 0001-01-01T00:00:00Z
    private const int MAX_EPOCH_MICROSECONDS = 253_402_300_799_999_999; // 9999-12-31T23:59:59.999999Z

    public int $epochMicroseconds;

    private function __construct(int|float $epochMicroseconds)
    {
        // PHP promotes overflowing integer arithmetic to float.
        if (
            !is_int($epochMicroseconds)
            || $epochMicroseconds < self::MIN_EPOCH_MICROSECONDS
            || $epochMicroseconds > self::MAX_EPOCH_MICROSECONDS
        ) {
            throw new \InvalidArgumentException('Instant outside the supported years 0001 to 9999.');
        }

        $this->epochMicroseconds = $epochMicroseconds;
    }

    public static function fromEpochMicroseconds(int $epochMicroseconds): self
    {
        return new self($epochMicroseconds);
    }

    /** Create an instant from whole Unix seconds. */
    public static function fromTimestamp(int $timestamp): self
    {
        return new self($timestamp * self::MICROSECONDS_PER_SECOND);
    }

    public static function fromDateTime(\DateTimeInterface $value): self
    {
        return new self(($value->getTimestamp() * self::MICROSECONDS_PER_SECOND) + $value->getMicrosecond());
    }

    public static function parse(string $value): self
    {
        // PostgreSQL's ISO output separates date and time with a space and can omit offset minutes.
        $timestamp = '(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)';
        $offset = '(?:Z|[+-](?:[01]\d|2[0-3])(?::[0-5]\d(?::[0-5]\d)?)?)';
        $parts = [];
        if (1 !== preg_match('/\A' . $timestamp . $offset . '\z/', $value, $parts)) {
            throw new \InvalidArgumentException('Expected an ISO timestamp with Z or an explicit offset.');
        }

        // PHP accepts overflowing calendar and clock fields.
        PlainDate::parse($parts[1]);
        PlainTime::parse($parts[2]);

        return self::fromDateTime(new \DateTimeImmutable($value));
    }

    /** Unix timestamp in seconds, rounded down as in DateTimeInterface::getTimestamp(). */
    public function timestamp(): int
    {
        $seconds = intdiv($this->epochMicroseconds, self::MICROSECONDS_PER_SECOND);

        return ($this->epochMicroseconds % self::MICROSECONDS_PER_SECOND) < 0 ? $seconds - 1 : $seconds;
    }

    public function toDateTimeImmutable(): \DateTimeImmutable
    {
        $seconds = $this->timestamp();
        $fraction = $this->epochMicroseconds - ($seconds * self::MICROSECONDS_PER_SECOND);

        return \DateTimeImmutable::createFromTimestamp($seconds)
            ->setMicrosecond($fraction)
            ->setTimezone(new \DateTimeZone('UTC'));
    }

    public function in(string|\DateTimeZone $timezone): ZonedDateTime
    {
        return new ZonedDateTime($this, $timezone);
    }

    public function add(Duration $duration): self
    {
        return new self($this->epochMicroseconds + $duration->inMicroseconds());
    }

    public function until(self $other): Duration
    {
        return Duration::microseconds($other->epochMicroseconds - $this->epochMicroseconds);
    }

    public function compareTo(self $other): int
    {
        return $this->epochMicroseconds <=> $other->epochMicroseconds;
    }

    public function format(string $format): string
    {
        return $this->toDateTimeImmutable()->format($format);
    }

    public function __toString(): string
    {
        $utc = $this->toDateTimeImmutable();

        return $utc->format(0 === $utc->getMicrosecond() ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
    }
}
