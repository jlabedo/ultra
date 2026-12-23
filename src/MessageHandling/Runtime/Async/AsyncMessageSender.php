<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

interface AsyncMessageSender
{
    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId;

    /** Remove all active messages for this queue and key. Already dispatched work may still complete. */
    public function cancel(string $key): void;
}
