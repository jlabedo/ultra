<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

/** Optional ordered flush for a sender whose message IDs were assigned while buffering. */
interface AsyncMessageBatchSender extends AsyncMessageSender
{
    /** @param non-empty-list<array{envelope: AsyncEnvelope, options: AsyncEnqueueOptions}> $messages */
    public function enqueueBatch(array $messages): void;
}
