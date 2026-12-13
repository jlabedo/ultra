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

    /** Serialize tag updates across the caller's transaction, independently of work layout.
     * @param list<array{family: string, tag: string}> $targets
     */
    public function lockTags(array $targets): void;

    /** @param list<string> $tags
     * @return array<array-key, string> opaque cursors keyed by tag
     */
    public function tagCursors(string $family, array $tags): array;

    /** Store opaque cursors or remove them with null in the same transaction as the refreshed data.
     * @param array<array-key, ?string> $cursors
     */
    public function saveTagCursors(string $family, array $cursors): void;

    /** Schedule traversal without associating a freshness receipt.
     * @param list<string> $works
     */
    public function scheduleTraversals(array $works): void;

    /** Register missing instances without scheduling them and return their IDs by family and key.
     * @param non-empty-list<array{id: string, family: string, work_key: string}> $instances
     * @return array<array-key, array<array-key, string>>
     */
    public function ensureWorks(array $instances): array;

    /** Read fixed work identities for families that never replace their works.
     * @param list<string> $families
     * @return list<array{id: string, family: string, work_key: string}>
     */
    public function registeredWorks(array $families): array;

    /** Hold shared family locks and read routes in the source transaction.
     * @param string|list<string> $families
     * @return list<array{id: string, family: string, work_key: string}>
     */
    public function routingWorks(string|array $families): array;

    /** Stabilize routing for these families through the caller's transaction.
     * @param list<string> $families
     */
    public function lockRouting(array $families, bool $exclusive = false): void;

    /**
     * Replace works and reroute pending requests under the exclusive routing lock.
     * The planner receives the latest opaque cursors by work key and returns new keys with their initial cursors.
     * @param list<string> $ids
     * @param callable(array<array-key, ?string>): array<array-key, ?string> $plan
     * @param null|callable(string, list<string>): string $routeTag Select a successor key for a pending tag.
     */
    public function replace(string $family, array $ids, callable $plan, ?callable $routeTag = null): void;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void;

    /** The caller owns the transaction and must roll it back if invalidation fails.
     * @param list<array{work: string, tag?: ?string}> $targets
     */
    public function invalidateInTransaction(array $targets): void;
}
