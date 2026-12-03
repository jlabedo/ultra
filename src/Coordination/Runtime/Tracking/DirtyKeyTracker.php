<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tracking;

/**
 * A coalesced, lost-update-safe ledger of pending work.
 *
 * Producers record coarse dirty markers as `(channel, key)` pairs; a counter
 * per pair absorbs repeats. A consumer reads the pending keys, processes them
 * against current state, and then `drainSeen()`s exactly the counters it
 * observed — so markers bumped concurrently during processing are not lost.
 *
 * `channel` is the coarse partition that selects *how* work is processed;
 * `key` is the fine-grained dirty unit within it. (For a projection: channel =
 * projection id, key = stream bucket. For a derived read model: channel = the
 * kind of entity, key = the entity id.)
 *
 * This is NOT an outbox: it carries no ordering and no payload, only "this key
 * is dirty." If you need ordered or payloaded delivery, use a different
 * primitive.
 */
interface DirtyKeyTracker
{
    /**
     * Record that `$key` within `$channel` has pending work, incrementing its
     * coalescing counter.
     */
    public function bump(string $channel, string $key): void;

    /**
     * Increment the counter once per distinct pair in the batch. An empty batch has no effect.
     *
     * @param list<array{channel: string, key: string}> $keys
     */
    public function bumpMany(array $keys): void;

    /**
     * The busiest pending keys across all channels (counter descending),
     * capped at `$limit`. Used to decide where work is waiting.
     *
     * @return list<PendingKey>
     */
    public function pending(int $limit = 256): array;

    /**
     * List distinct channels with pending work in channel order, strictly after the optional cursor.
     * The ordering follows the backend's string comparison. A non-positive limit yields no channels.
     *
     * @return list<string>
     */
    public function pendingChannels(?string $after = null, int $limit = 256): array;

    /**
     * Pending keys within a single channel (counter descending), capped at
     * `$limit`.
     *
     * @return list<PendingKey>
     */
    public function pendingForChannel(string $channel, int $limit = 256): array;

    /**
     * Subtract the observed counters from the live ones, flooring at zero.
     *
     * `$seen` maps key => the counter value the caller observed before
     * processing. Concurrent bumps that happened after observation remain,
     * leaving the key pending for the next cycle. Returns the number of keys
     * whose positive live counter was reduced by a positive observed counter.
     * Missing keys, already drained keys and non-positive observations do not
     * contribute to the count.
     *
     * @param array<array-key, int> $seen Numeric string keys are stored as integers by PHP.
     */
    public function drainSeen(string $channel, array $seen): int;
}
