<?php

declare(strict_types=1);

namespace Ultra\Messages\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Command extends MessageType
{
    public function __construct(string $name = '')
    {
        parent::__construct($name);
    }
}
