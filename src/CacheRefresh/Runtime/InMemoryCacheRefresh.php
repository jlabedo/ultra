<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Single-process backend. Pending work and cursor participate in the storage transaction. */
final readonly class InMemoryCacheRefresh implements SynchronousCacheRefresh
{
    /** @var InMemoryArray<array<array-key,array{family:string, work_key:string, phase:string, signature:?string, cursor:?string}>> */
    private InMemoryArray $works;
    /** @var InMemoryArray<array<array-key,list<?string>>> */
    private InMemoryArray $requests;
    /** @var InMemoryArray<array<array-key,true>> */
    private InMemoryArray $wakes;

    /** @var InMemoryArray<array<array-key,true>> */
    private InMemoryArray $continuations;

    public function __construct(
        InMemoryStorage $storage,
        private TransactionManager $transactions,
    ) {
        /** @var array<array-key,array{family:string, work_key:string, phase:string, signature:?string, cursor:?string}> $works */
        $works = [];
        /** @var array<array-key,list<?string>> $requests */
        $requests = [];
        /** @var array<array-key,true> $pending */
        $pending = [];
        $this->works = $storage->array(self::class . '.works', $works);
        $this->requests = $storage->array(self::class . '.requests', $requests);
        $this->continuations = $storage->array(self::class . '.continuations', $pending);
        $this->wakes = $storage->array(self::class . '.wakes', $pending);
    }

    public function activate(string $id, string $family, string $key, ?string $signature = null): bool
    {
        if (isset($this->works->values[$id])) {
            $work = $this->works->values[$id];
            if ($family !== $work['family'] || $key !== $work['work_key']) {
                throw new \LogicException('The work ID already belongs to a different family or key.');
            }
            return false;
        }
        foreach ($this->works->values as $work) {
            if ($family === $work['family'] && $key === $work['work_key']) {
                throw new \LogicException('The work key is already registered.');
            }
        }
        $this->works->values[$id] = [
            'family' => $family,
            'work_key' => $key,
            'signature' => $signature,
            'cursor' => null,
            'phase' => 'building',
        ];
        $this->invalidate([['work' => $id]]);
        return true;
    }

    public function works(string|array $families, ?array $keys = null): array
    {
        $result = [];
        foreach ($this->works->values as $id => $work) {
            if (
                !in_array($work['family'], (array) $families, true)
                || null !== $keys && !in_array($work['work_key'], $keys, true)
            ) {
                continue;
            }

            $result[] = [
                'id' => (string) $id,
                'family' => $work['family'],
                'work_key' => $work['work_key'],
                'phase' => $work['phase'],
                'signature' => $work['signature'],
            ];
        }
        return $result;
    }

    public function routingWorks(string|array $families): array
    {
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Routing locks require an active transaction.');
        }
        return $this->works($families);
    }

    public function lockRouting(array $families, bool $exclusive = false): void
    {
        // The memory transaction executes on a single thread.
    }

    public function replace(string $family, array $ids, callable $plan): void
    {
        $this->transactions->transactional(function () use ($family, $ids, $plan): void {
            $cursors = [];
            foreach ($ids as $id) {
                $work = $this->works->values[$id] ?? null;
                if (
                    null === $work
                    || $work['family'] !== $family
                    || 'building' !== $work['phase']
                    || null !== $work['signature']
                    || [] !== array_filter(
                        $this->requests->values[$id] ?? [],
                        static fn(?string $tag): bool => null !== $tag,
                    )
                ) {
                    throw new \LogicException('Only asynchronous whole work can be replaced.');
                }
                $cursors[$work['work_key']] = $work['cursor'];
            }
            if ([] === $ids || count($cursors) !== count($ids) || [] === ($new = $plan($cursors))) {
                throw new \LogicException('Invalid replacement.');
            }
            foreach ($this->works($family, array_map(strval(...), array_keys($new))) as $existing) {
                if (!in_array($existing['id'], $ids, true)) {
                    throw new \LogicException('Duplicate replacement key.');
                }
            }
            foreach ($ids as $id) {
                unset(
                    $this->works->values[$id],
                    $this->requests->values[$id],
                    $this->wakes->values[$id],
                    $this->continuations->values[$id],
                );
            }
            foreach ($new as $key => $cursor) {
                $id = bin2hex(random_bytes(16));
                $this->works->values[$id] = [
                    'family' => $family,
                    'work_key' => (string) $key,
                    'phase' => 'building',
                    'signature' => null,
                    'cursor' => $cursor,
                ];
                $this->invalidate([['work' => $id]]);
            }
        }, TransactionMode::JoinOrStart);
    }

    public function invalidate(array $targets, bool $wake = true): void
    {
        foreach ($targets as $target) {
            $id = $target['work'];
            if ('building' !== ($this->works->values[$id]['phase'] ?? null)) {
                throw new \LogicException('Historical invalidation requires a building work.');
            }
        }
        foreach ($targets as $target) {
            $id = $target['work'];
            $this->requests->values[$id][] = $target['tag'] ?? null;
            if ($wake) {
                $this->wakes->values[$id] = true;
            }
        }
    }

    public function invalidateInTransaction(array $targets, bool $wake = true): void
    {
        if ([] !== $targets && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $this->invalidate($targets, $wake);
    }

    /** @param list<string> $works */
    public function wake(array $works): void
    {
        foreach ($works as $id) {
            if (!([] !== ($this->requests->values[$id] ?? []) || isset($this->continuations->values[$id]))) {
                continue;
            }

            $this->wakes->values[$id] = true;
        }
    }

    public function refreshPage(string $id, RefreshWork $handler, ?string $signature = null): bool
    {
        return $this->rebuild($id, $handler, false, $signature);
    }

    public function goLive(string $id, RefreshWork $handler, ?string $signature = null): void
    {
        $this->rebuild($id, $handler, true, $signature);
    }

    private function rebuild(string $id, RefreshWork $handler, bool $activate, ?string $signature): bool
    {
        return $this->transactions->transactional(
            function () use ($id, $handler, $activate, $signature): bool {
                $work = $this->works->values[$id] ?? throw new \LogicException('Unknown work.');
                if ($work['signature'] !== $signature) {
                    throw new \LogicException('Incompatible refresh definition.');
                }
                if ('live' === $work['phase']) {
                    return false;
                }
                $continuing = isset($this->continuations->values[$id]);
                $repeat = $activate && $continuing && in_array(null, $this->requests->values[$id] ?? [], true);
                if (!$activate && !$continuing) {
                    $this->requests->values[$id] = array_values(array_filter(
                        $this->requests->values[$id] ?? [],
                        static fn(?string $tag): bool => null !== $tag,
                    ));
                }
                $progress = RefreshTraversal::run($handler, $work['work_key'], $work['cursor'], $activate, $repeat);
                $work['cursor'] = $progress->cursor;
                if ($activate) {
                    $tags = array_filter(
                        $this->requests->values[$id] ?? [],
                        static fn(?string $tag): bool => null !== $tag,
                    );
                    foreach (array_chunk(array_unique($tags), 100) as $batch) {
                        /** @var non-empty-list<string> $batch */
                        $handler->refreshTags($work['work_key'], $batch);
                    }
                    unset($this->wakes->values[$id], $this->requests->values[$id], $this->continuations->values[$id]);
                    $work['phase'] = 'live';
                } elseif ($progress->more) {
                    $this->continuations->values[$id] = true;
                    $this->wakes->values[$id] = true;
                } else {
                    unset($this->continuations->values[$id]);
                }
                $this->works->values[$id] = $work;
                return $progress->more;
            },
            TransactionMode::JoinOrStart,
        );
    }

    /** @param array<string, RefreshWork> $families
     * @param null|callable(string):bool $enabled Additional filter on eligible work keys.
     */
    public function processOne(array $families, ?callable $enabled = null): bool
    {
        return $this->transactions->transactional(function () use ($families, $enabled): bool {
            $id = array_find_key(
                $this->wakes->values,
                fn(bool $pending, string|int $id): bool => (
                    isset($families[$this->works->values[$id]['family']])
                    && (null === $enabled || $enabled($this->works->values[$id]['work_key']))
                ),
            );
            if (null === $id) {
                return false;
            }
            $work = $this->works->values[$id];
            $handler = $families[$work['family']];
            if (
                $handler instanceof SignedRefreshWork
                && $handler->signature($work['work_key']) !== $work['signature']
            ) {
                throw new \LogicException('Worker has an incompatible refresh definition.');
            }
            unset($this->wakes->values[$id]);
            $continuing = isset($this->continuations->values[$id]);
            $requests = $continuing ? [null] : array_splice($this->requests->values[$id], 0, 100);
            unset($this->continuations->values[$id]);
            if (in_array(null, $requests, true)) {
                $progress = $handler->refresh($work['work_key'], $work['cursor']);
                $this->works->values[$id]['cursor'] = $progress->cursor;
                if ($progress->more) {
                    $this->continuations->values[$id] = true;
                }
            }
            $tags = array_values(array_unique(array_filter($requests, static fn(?string $tag): bool => null !== $tag)));
            if ([] !== $tags) {
                $handler->refreshTags($work['work_key'], $tags);
            }
            if ([] !== $this->requests->values[$id] || isset($this->continuations->values[$id])) {
                $this->wakes->values[$id] = true;
            }
            return true;
        }, TransactionMode::JoinOrStart);
    }
}
