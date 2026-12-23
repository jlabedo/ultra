<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

/** Optional fast path for transports that can lock schedule keys together. */
interface ScheduledMessageBatch extends AsyncMessageSender, ScheduledMessageCanceller
{
    /**
     * Apply writes in call order. Each string cancels a non-empty schedule key.
     *
     * @param list<string|array{envelope: AsyncEnvelope, options: AsyncEnqueueOptions}> $operations
     */
    public function writeBatch(array $operations): void;
}
