<?php

declare(strict_types=1);

namespace Ultra\Messages\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
readonly class MessageType
{
    public function __construct(
        public string $name,
    ) {}
}
