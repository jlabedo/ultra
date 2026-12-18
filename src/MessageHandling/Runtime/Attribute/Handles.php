<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
readonly class Handles
{
    public function __construct(
        public int $priority = 0,
    ) {}
}
