<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Single-process backend. Pending work and cursor participate in the storage transaction. */
final readonly class InMemoryCacheRefresh implements CacheRefresh
{
    /** @var InMemoryArray<array<array-key,array{family:string, work_key:string, cursor:?string}>> */
    private InMemoryArray $works;
    /** @var InMemoryArray<array<array-key,list<?string>>> */
    private InMemoryArray $requests;
    /** @var InMemoryArray<array<array-key,true>> */
    private InMemoryArray $continuations;

    public function __construct(
        InMemoryStorage $storage,
        private TransactionManager $transactions,
    ) {
        /** @var array<array-key,array{family:string, work_key:string, cursor:?string}> $works */
        $works = [];
        /** @var array<array-key,list<?string>> $requests */
        $requests = [];
        /** @var array<array-key,true> $pending */
        $pending = [];
        $this->works = $storage->array(self::class . '.works', $works);
        $this->requests = $storage->array(self::class . '.requests', $requests);
        $this->continuations = $storage->array(self::class . '.continuations', $pending);
    }

    public function activate(string $id, string $family, string $key): bool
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
            'cursor' => null,
        ];
        $this->invalidate([['work' => $id]]);
        return true;
    }

    public function routingWorks(string|array $families): array
    {
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Routing locks require an active transaction.');
        }
        $result = [];
        foreach ($this->works->values as $id => $work) {
            if (!in_array($work['family'], (array) $families, true)) {
                continue;
            }

            $result[] = [
                'id' => (string) $id,
                'family' => $work['family'],
                'work_key' => $work['work_key'],
            ];
        }
        return $result;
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
                    || [] !== array_filter(
                        $this->requests->values[$id] ?? [],
                        static fn(?string $tag): bool => null !== $tag,
                    )
                ) {
                    throw new \LogicException('Only works in the family without tagged invalidations can be replaced.');
                }
                $cursors[$work['work_key']] = $work['cursor'];
            }
            if ([] === $ids || count($cursors) !== count($ids) || [] === ($new = $plan($cursors))) {
                throw new \LogicException('Invalid replacement.');
            }
            foreach ($this->routingWorks($family) as $existing) {
                if (array_key_exists($existing['work_key'], $new) && !in_array($existing['id'], $ids, true)) {
                    throw new \LogicException('Duplicate replacement key.');
                }
            }
            foreach ($ids as $id) {
                unset($this->works->values[$id], $this->requests->values[$id], $this->continuations->values[$id]);
            }
            foreach ($new as $key => $cursor) {
                $id = bin2hex(random_bytes(16));
                $this->works->values[$id] = [
                    'family' => $family,
                    'work_key' => (string) $key,
                    'cursor' => $cursor,
                ];
                $this->invalidate([['work' => $id]]);
            }
        }, TransactionMode::JoinOrStart);
    }

    public function invalidate(array $targets): void
    {
        foreach ($targets as $target) {
            $id = $target['work'];
            if (!isset($this->works->values[$id])) {
                throw new \LogicException('Unknown work.');
            }
        }
        foreach ($targets as $target) {
            $id = $target['work'];
            $this->requests->values[$id][] = $target['tag'] ?? null;
        }
    }

    public function invalidateInTransaction(array $targets): void
    {
        if ([] !== $targets && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $this->invalidate($targets);
    }

    /** @param array<string, RefreshWork> $families
     * @param null|callable(string):bool $enabled Additional filter on eligible work keys.
     */
    public function processOne(array $families, ?callable $enabled = null): bool
    {
        return $this->transactions->transactional(function () use ($families, $enabled): bool {
            $id = array_find_key(
                $this->requests->values,
                fn(array $requests, string|int $id): bool => (
                    ([] !== $requests || isset($this->continuations->values[$id]))
                    && isset($families[$this->works->values[$id]['family']])
                    && (null === $enabled || $enabled($this->works->values[$id]['work_key']))
                ),
            );
            if (null === $id) {
                return false;
            }
            $work = $this->works->values[$id];
            $handler = $families[$work['family']];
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
            $remaining = $this->requests->values[$id];
            unset($this->requests->values[$id]);
            if ([] !== $remaining || isset($this->continuations->values[$id])) {
                $this->requests->values[$id] = $remaining;
            }
            return true;
        }, TransactionMode::JoinOrStart);
    }
}
