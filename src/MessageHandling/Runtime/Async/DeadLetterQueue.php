<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\Time\Instant;

/** @template-covariant TEnvelope of object */
interface DeadLetterQueue
{
    public function countFailed(): int;

    /**
     * List dead letters strictly after the optional cursor, in ascending order of failure time and message identifier.
     *
     * @return list<DeadLetter<TEnvelope>>
     */
    public function listFailed(int $limit = 100, ?DeadLetterCursor $after = null): array;

    /** @return DeadLetter<TEnvelope>|null */
    public function inspectFailed(AsyncMessageId $messageId): ?DeadLetter;

    /** Return true if a dead letter was put back in the queue. */
    public function replayFailed(AsyncMessageId $messageId): bool;

    /** Permanently delete a dead letter from this queue, returning false if absent. */
    public function discardFailed(AsyncMessageId $messageId): bool;

    /** Delete up to $limit dead letters strictly before $before, oldest first. Return the number deleted. */
    public function purgeFailedBefore(Instant $before, int $limit = 1000): int;
}
