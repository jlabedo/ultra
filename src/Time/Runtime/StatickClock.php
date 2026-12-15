<?php

declare(strict_types=1);

namespace Ultra\Time;

final class StatickClock implements ClockInterface
{
    public function __construct(
        private \DateTimeImmutable $now,
    ) {}

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function instant(): Instant
    {
        return Instant::fromDateTime($this->now);
    }

    public function setNow(\DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    public function sleep(Duration $duration): void
    {
        $next = $this->instant()->add($duration)->toDateTimeImmutable();
        $this->now = $this->now->setTimestamp($next->getTimestamp())->setMicrosecond($next->getMicrosecond());
    }
}
