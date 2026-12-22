<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface CacheRefresh
{
    public function pending(): RefreshQueue;

    public function tracking(): RefreshTracking;

    /** Register a work and optionally record its initial refresh request. */
    public function activate(string $id, string $family, string $key, bool $schedule = true): bool;

    /** A retained traversal cursor and no recorded request for this work at the time of the check. */
    public function isUpToDate(string $id): bool;

    /** A retained traversal cursor with no pending continuation. New invalidations may still be queued. */
    public function hasCompletedTraversal(string $id): bool;

    public function loadCursor(string $id): ?string;

    /** Read global and local progress together after acquiring the scope locks.
     * @param non-empty-list<string> $tags
     * @return array{?string, array<array-key, string>}
     */
    public function loadCursors(string $id, array $tags): array;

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
     * Optionally lock all supplied scopes before returning. Read cursors in a later statement.
     * @param list<array{work: string, tag: string}> $locks
     * @param non-empty-list<RefreshInstance> $instances
     * @return array<array-key, true>
     */
    public function ensureWorks(array $instances, array $locks = []): array;

    /** Register instances and attach current receipts to their first pass if it still covers these writes.
     * @param non-empty-list<RefreshInstance> $instances
     * @return array<array-key, true> Covered work IDs
     */
    public function coverByInitialTraversal(array $instances): array;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void;

    /** The caller owns the transaction and must roll it back if invalidation fails.
     * @param list<array{work: string, tag?: ?string}> $targets
     */
    public function invalidateInTransaction(array $targets): void;
}
