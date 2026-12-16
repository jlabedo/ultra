<?php

declare(strict_types=1);

namespace Ultra\Time;

/** An instant viewed in a named timezone, including its offset rules. */
final readonly class ZonedDateTime
{
    use TemporalComparison;

    private \DateTimeImmutable $local;
    public string $timezone;

    public function __construct(Instant $instant, string|\DateTimeZone $timezone)
    {
        $zone = self::zone($timezone);
        if (false === $zone->getTransitions(0, 0)) {
            throw new \InvalidArgumentException('A named timezone is required.');
        }

        $this->timezone = $zone->getName();
        $this->local = $instant->toDateTimeImmutable()->setTimezone($zone);
        $year = (int) $this->local->format('Y');
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException('Local date outside the supported years 0001 to 9999.');
        }
    }

    public static function fromLocal(
        PlainDate $date,
        PlainTime $time,
        string|\DateTimeZone $timezone,
        string $disambiguation = 'reject',
    ): self {
        if (!in_array($disambiguation, ['compatible', 'earlier', 'later', 'reject'], true)) {
            throw new \InvalidArgumentException('Unknown local time disambiguation.');
        }
        $zone = self::zone($timezone);
        // Read the wall fields as UTC to look up all possible offsets without PHP choosing one for us.
        $wall = new \DateTimeImmutable("{$date}T{$time}Z");
        $timestamp = $wall->getTimestamp();
        $transitions = $zone->getTransitions($timestamp - 86_400, $timestamp + 86_400);
        if (false === $transitions) {
            throw new \InvalidArgumentException('A named timezone is required.');
        }

        $match = null;
        $previousOffset = null;
        foreach ($transitions as $transition) {
            $offset = (int) $transition['offset'];
            // A forward transition skips the local interval between the two offsets.
            if (
                null !== $previousOffset
                && $timestamp >= ($transition['ts'] + $previousOffset)
                && $timestamp < ($transition['ts'] + $offset)
                && 'reject' !== $disambiguation
            ) {
                $selected = 'earlier' === $disambiguation ? $offset : $previousOffset;
                $match = $wall->setTimestamp($timestamp - $selected)->setMicrosecond($time->microsecond);
                break;
            }
            $previousOffset = $offset;
            $candidate = $wall->setTimestamp($timestamp - $offset)->setMicrosecond($time->microsecond);
            if ($zone->getOffset($candidate) !== $offset) {
                continue;
            }
            if (null !== $match && $match->getTimestamp() !== $candidate->getTimestamp()) {
                if ('reject' === $disambiguation) {
                    throw new \InvalidArgumentException("Ambiguous local time {$date}T{$time} in {$zone->getName()}.");
                }
                $match = 'later' === $disambiguation ? max($match, $candidate) : min($match, $candidate);
                continue;
            }
            $match = $candidate;
        }
        if (null === $match) {
            throw new \InvalidArgumentException("Nonexistent local time {$date}T{$time} in {$zone->getName()}.");
        }

        return new self(Instant::fromDateTime($match), $zone);
    }

    public static function parse(string $value): self
    {
        $parts = [];
        if (1 !== preg_match('/\A(.+)\[([^\[\]]+)\]\z/', $value, $parts)) {
            throw new \InvalidArgumentException('Expected an ISO timestamp with an offset and a bracketed timezone.');
        }

        $result = Instant::parse($parts[1])->in($parts[2]);
        if (!str_starts_with($parts[1], $result->local->format('Y-m-d\TH:i:s'))) {
            throw new \InvalidArgumentException('Offset does not match the timezone at this instant.');
        }

        return $result;
    }

    public function date(): PlainDate
    {
        return PlainDate::parse($this->local->format('Y-m-d'));
    }

    public function time(): PlainTime
    {
        return PlainTime::parse($this->local->format('H:i:s.u'));
    }

    public function toPlainDateTime(): PlainDateTime
    {
        return new PlainDateTime($this->date(), $this->time());
    }

    public function toInstant(): Instant
    {
        return Instant::fromDateTime($this->local);
    }

    public function toDateTimeImmutable(): \DateTimeImmutable
    {
        return $this->local;
    }

    public function in(string|\DateTimeZone $timezone): self
    {
        return $this->toInstant()->in($timezone);
    }

    public function add(Duration $duration): self
    {
        return $this->toInstant()->add($duration)->in($this->timezone);
    }

    public function addDays(int $days): self
    {
        return 0 === $days ? $this : $this->date()->addDays($days)->at($this->time(), $this->timezone);
    }

    public function compareTo(self $other): int
    {
        return $this->local <=> $other->local;
    }

    public function equals(self $other): bool
    {
        return $this->timezone === $other->timezone && 0 === $this->compareTo($other);
    }

    public function format(string $format): string
    {
        return $this->local->format($format);
    }

    public function __toString(): string
    {
        $format = 0 === $this->local->getMicrosecond() ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP';
        // Some historical offsets include seconds, which PHP's P format drops.
        $seconds = abs($this->local->getOffset()) % 60;
        $suffix = 0 === $seconds ? '' : sprintf(':%02d', $seconds);

        return $this->local->format($format) . "{$suffix}[{$this->timezone}]";
    }

    private static function zone(string|\DateTimeZone $timezone): \DateTimeZone
    {
        try {
            return is_string($timezone) ? new \DateTimeZone($timezone) : $timezone;
        } catch (\DateInvalidTimeZoneException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), previous: $exception);
        }
    }
}
