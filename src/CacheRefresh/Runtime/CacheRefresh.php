<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface CacheRefresh
{
    public function tracking(): RefreshTracking;

    /** Register a work and record its initial refresh request. */
    public function activate(string $id, string $family, string $key): bool;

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
     * Replace works with whole-work invalidations under the exclusive routing lock.
     * The planner receives the latest opaque cursors by work key and returns new keys with their initial cursors.
     * @param list<string> $ids
     * @param callable(array<array-key, ?string>): array<array-key, ?string> $plan
     */
    public function replace(string $family, array $ids, callable $plan): void;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void;

    /** The caller owns the transaction and must roll it back if invalidation fails.
     * @param list<array{work: string, tag?: ?string}> $targets
     */
    public function invalidateInTransaction(array $targets): void;
}
