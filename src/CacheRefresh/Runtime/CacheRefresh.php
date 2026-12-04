<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface CacheRefresh
{
    public function activate(string $id, string $family, string $key, ?string $signature = null): bool;

    /** Lock routed works until the source transaction ends.
     * @param ?list<string> $keys
     * @return list<array{id: string, work_key: string, phase: string, signature: ?string}>
     */
    public function works(string $family, ?array $keys = null): array;

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets, bool $wake = true): void;

    /** @param list<string> $works */
    public function wake(array $works): void;

    /** Run one historical page. True means the work has another page. */
    public function refreshPage(string $id, RefreshWork $handler, ?string $signature = null): bool;
}
