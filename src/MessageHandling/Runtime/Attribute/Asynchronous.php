<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Asynchronous
{
    /** @param string $route Stable handler identity stored in queued messages and dead letters. */
    public function __construct(
        public string $route,
        public string $channel = 'default',
    ) {
        if (1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $route)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid async route "%s". Expected [a-zA-Z0-9][a-zA-Z0-9._-]*.',
                $route,
            ));
        }
    }
}
