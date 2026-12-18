<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler\Tests\Fixtures;

use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;

#[Command]
final readonly class GreetingMessage
{
    public function __construct(
        public string $name,
    ) {}
}

#[Command]
final readonly class FarewellMessage
{
    public function __construct(
        public string $name,
    ) {}
}

#[Command]
final readonly class EmptyMessage {}

final readonly class RecordedEvent
{
    public function __construct(
        public string $payload,
    ) {}
}

#[Command]
final readonly class ProcessEntityMessage
{
    public function __construct(
        public string $entityId,
    ) {}
}

#[Command]
final readonly class ProcessPairMessage
{
    public function __construct(
        public string $leftId,
        public string $rightId,
    ) {}
}

#[Query]
final readonly class SelfGreetingMessage
{
    public function __construct(
        public string $name,
    ) {}

    #[Handles]
    public function greet(): string
    {
        return 'Hello, ' . $this->name . '!';
    }
}
