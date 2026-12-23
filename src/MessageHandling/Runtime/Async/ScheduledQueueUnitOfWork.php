<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

/** Use one ordered buffer for both capabilities of a scheduled queue. */
final class ScheduledQueueUnitOfWork extends AsyncQueueUnitOfWork implements ScheduledMessageCanceller
{
    public function __construct(AsyncMessageSender&ScheduledMessageCanceller $queue)
    {
        parent::__construct($queue);
    }

    public function cancel(string $key): void
    {
        if ('' === $key) {
            throw new \InvalidArgumentException('Async cancellation requires a non-empty key.');
        }

        $this->pending[] = $key;
    }
}
