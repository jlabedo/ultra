<?php

declare(strict_types=1);

namespace Ultra\Time;

interface ClockInterface extends \Psr\Clock\ClockInterface
{
    public function instant(): Instant;

    public function sleep(Duration $duration): void;
}
