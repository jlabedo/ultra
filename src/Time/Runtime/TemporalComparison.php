<?php

declare(strict_types=1);

namespace Ultra\Time;

/** @internal */
trait TemporalComparison
{
    abstract public function compareTo(self $other): int;

    public function isBefore(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function isAfter(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function equals(self $other): bool
    {
        return 0 === $this->compareTo($other);
    }
}
