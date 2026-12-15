<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\Time\Instant;

final readonly class AsyncDelivery
{
    public function __construct(
        public AsyncMessageId $messageId,
        public AsyncEnvelope $envelope,
        public string $leaseId,
        public int $attempts,
        public Instant $leasedUntil,
        public string $queueName,
    ) {
        if ('' === $leaseId) {
            throw new \InvalidArgumentException('Async delivery lease id must be a non-empty string.');
        }
    }
}
