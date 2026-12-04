<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface CacheRefresh
{
    public function activate(string $id, string $family, string $key, ?string $signature = null): bool;

    /** Lock routed works until the source transaction ends.
     * @param string|list<string> $families
     * @param ?list<string> $keys
     * @return list<array{id: string, family: string, work_key: string, phase: string, signature: ?string}>
     */
    public function works(string|array $families, ?array $keys = null): array;

    /** Hold shared family locks and read asynchronous routes in the source transaction.
     * Use works() for decisions that must synchronize with live cutover.
     * @param string|list<string> $families
     * @return list<array{id: string, family: string, work_key: string, phase: string, signature: ?string}>
     */
    public function routingWorks(string|array $families): array;

    /** Stabilize routing for these families through the caller's transaction.
     * @param list<string> $families
     */
    public function lockRouting(array $families, bool $exclusive = false): void;

    /**
     * Replace whole-work-only building works under the exclusive routing lock.
     * The planner receives the latest opaque cursors by work key and returns new keys with their initial cursors.
     * @param list<string> $ids
     * @param callable(array<array-key, ?string>): array<array-key, ?string> $plan
     */
    public function replace(string $family, array $ids, callable $plan): void;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets, bool $wake = true): void;

    /** The caller owns the transaction and must roll it back if invalidation fails.
     * @param list<array{work: string, tag?: ?string}> $targets
     */
    public function invalidateInTransaction(array $targets, bool $wake = true): void;

    /** @param list<string> $works */
    public function wake(array $works): void;

    /** Run one historical page. True means the work has another page. */
    public function refreshPage(string $id, RefreshWork $handler, ?string $signature = null): bool;
}
