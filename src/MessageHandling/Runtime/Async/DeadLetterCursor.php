<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\Time\Instant;

final readonly class DeadLetterCursor
{
    public function __construct(
        public Instant $failedAt,
        public AsyncMessageId $messageId,
    ) {}

    public function compareTo(self $other): int
    {
        $byFailureTime = $this->failedAt <=> $other->failedAt;

        return 0 !== $byFailureTime ? $byFailureTime : strcmp($this->messageId->value, $other->messageId->value);
    }
}
