<?php

declare(strict_types=1);

namespace Ultra\Time;

/** A wall-clock time without a date or timezone. */
final readonly class PlainTime
{
    use TemporalComparison;

    public function __construct(
        public int $hour,
        public int $minute,
        public int $second = 0,
        public int $microsecond = 0,
    ) {
        if (
            $hour < 0
            || $hour > 23
            || $minute < 0
            || $minute > 59
            || $second < 0
            || $second > 59
            || $microsecond < 0
            || $microsecond > 999_999
        ) {
            throw new \InvalidArgumentException('Invalid time of day.');
        }
    }

    public static function parse(string $value): self
    {
        $parts = [];
        if (1 !== preg_match('/\A(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?\z/', $value, $parts)) {
            throw new \InvalidArgumentException('Expected an ISO time (HH:MM or HH:MM:SS with optional microseconds).');
        }

        return new self(
            (int) $parts[1],
            (int) $parts[2],
            (int) ($parts[3] ?? 0),
            (int) str_pad($parts[4] ?? '', 6, '0'),
        );
    }

    public function compareTo(self $other): int
    {
        $left = [$this->hour, $this->minute, $this->second, $this->microsecond];
        $right = [$other->hour, $other->minute, $other->second, $other->microsecond];

        return $left <=> $right;
    }

    public function __toString(): string
    {
        $seconds = sprintf('%02d:%02d:%02d', $this->hour, $this->minute, $this->second);

        return 0 === $this->microsecond ? $seconds : sprintf('%s.%06d', $seconds, $this->microsecond);
    }
}
