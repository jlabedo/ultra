<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

interface ScheduledMessageCanceller
{
    /** Remove all active messages for this queue and key. Already dispatched work may still complete. */
    public function cancel(string $key): void;
}
