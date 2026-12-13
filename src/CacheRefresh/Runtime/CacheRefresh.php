<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface CacheRefresh
{
    public function pending(): RefreshQueue;

    public function tracking(): RefreshTracking;

    /** Register a work and optionally record its initial refresh request. */
    public function activate(string $id, string $family, string $key, bool $schedule = true): bool;

    public function loadCursor(string $id): ?string;

    /** Serialize scope updates within a work until commit.
     * @param list<array{work: string, tag: string}> $targets
     */
    public function lockTags(array $targets): void;

    /** @param list<string> $tags
     * @return array<array-key, string> opaque cursors keyed by tag
     */
    public function tagCursors(string $work, array $tags): array;

    /** Store opaque cursors or remove them with null in the same transaction as the refreshed data.
     * @param array<array-key, ?string> $cursors
     */
    public function saveTagCursors(string $work, array $cursors): void;

    /** Schedule traversal without associating a freshness receipt.
     * @param list<string> $works
     */
    public function scheduleTraversals(array $works): void;

    /** Register fixed instances without scheduling them. Return the IDs created by this call.
     * @param non-empty-list<RefreshInstance> $instances
     * @return array<array-key, true>
     */
    public function ensureWorks(array $instances): array;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void;

    /** The caller owns the transaction and must roll it back if invalidation fails.
     * @param list<array{work: string, tag?: ?string}> $targets
     */
    public function invalidateInTransaction(array $targets): void;
}
