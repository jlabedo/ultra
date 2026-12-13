<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/**
 * Single-process backend. Pending work and cursor participate in the storage transaction.
 * @phpstan-type Request array{tag: ?string, receipts: list<string>, continuation: bool}
 */
final readonly class InMemoryCacheRefresh implements CacheRefresh
{
    /** @var InMemoryArray<array<array-key,array{family:string, work_key:string, cursor:?string}>> */
    private InMemoryArray $works;
    /** @var InMemoryArray<array<array-key,list<Request>>> */
    private InMemoryArray $requests;
    /** @var InMemoryArray<array<array-key, array<array-key, string>>> */
    private InMemoryArray $tagCursors;
    /** @var InMemoryArray<array<string, non-empty-list<string>>> */
    private InMemoryArray $receipts;
    private RefreshQueue $pending;
    private RefreshTracking $tracking;

    public function __construct(
        InMemoryStorage $storage,
        private TransactionManager $transactions,
    ) {
        /** @var array<array-key,array{family:string, work_key:string, cursor:?string}> $works */
        $works = [];
        /** @var array<array-key,list<Request>> $requests */
        $requests = [];
        /** @var array<array-key, array<array-key, string>> $tagCursors */
        $tagCursors = [];
        $this->works = $storage->array(self::class . '.works', $works);
        $this->requests = $storage->array(self::class . '.requests', $requests);
        $this->tagCursors = $storage->array(self::class . '.tagCursors', $tagCursors);
        /** @var array<string, non-empty-list<string>> $receipts */
        $receipts = [];
        $this->receipts = $storage->array(self::class . '.receipts', $receipts);
        $this->pending = new RefreshQueue($this);
        $this->tracking = new RefreshTracking($this->receiptStatus(...), $transactions->isTransactionActive(...));
    }

    public function pending(): RefreshQueue
    {
        return $this->pending;
    }

    public function tracking(): RefreshTracking
    {
        return $this->tracking;
    }

    /** @return ?array{expected: list<string>, pending: list<string>} */
    private function receiptStatus(string $id): ?array
    {
        $expected = $this->receipts->values[$id] ?? null;
        if (null === $expected) {
            return null;
        }

        $pending = [];
        foreach ($this->requests->values as $work => $requests) {
            $receipts = [];
            foreach ($requests as $request) {
                array_push($receipts, ...$request['receipts']);
            }
            if (in_array($id, $receipts, true)) {
                $pending[] = $this->works->values[$work]['family'];
            }
        }

        return ['expected' => $expected, 'pending' => $pending];
    }

    public function activate(string $id, string $family, string $key, bool $schedule = true): bool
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
        if ($schedule) {
            $this->invalidate([['work' => $id]]);
        }
        return true;
    }

    public function loadCursor(string $id): ?string
    {
        $work = $this->works->values[$id] ?? throw new \LogicException('The refresh work is not registered: ' . $id);
        return $work['cursor'];
    }

    public function lockTags(array $targets): void
    {
        if ([] !== $targets && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Tag locks require an active transaction.');
        }
    }

    public function tagCursors(string $family, array $tags): array
    {
        return array_intersect_key($this->tagCursors->values[$family] ?? [], array_flip($tags));
    }

    public function saveTagCursors(string $family, array $cursors): void
    {
        if ([] === $cursors) {
            return;
        }
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Saving tag cursors requires an active transaction.');
        }
        foreach ($cursors as $tag => $cursor) {
            if (null === $cursor) {
                unset($this->tagCursors->values[$family][$tag]);
                continue;
            }
            $this->tagCursors->values[$family][$tag] = $cursor;
        }
    }

    public function scheduleTraversals(array $works): void
    {
        if ([] !== $works && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Scheduling traversal requires an active transaction.');
        }
        foreach (array_unique($works) as $id) {
            if (!isset($this->works->values[$id])) {
                throw new \LogicException('Unknown work.');
            }
            $this->requests->values[$id][] = ['tag' => null, 'receipts' => [], 'continuation' => false];
        }
    }

    public function routingWorks(string|array $families): array
    {
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Routing locks require an active transaction.');
        }
        return $this->registeredWorks((array) $families);
    }

    public function ensureWorks(array $instances): array
    {
        $known = [];
        foreach ($this->routingWorks(array_column($instances, 'family')) as $row) {
            $known[$row['family']][$row['work_key']] = $row['id'];
        }
        $ids = [];
        foreach ($instances as ['family' => $family, 'work_key' => $key, 'id' => $id]) {
            if (!isset($known[$family][$key])) {
                $this->activate($id, $family, $key, schedule: false);
                $known[$family][$key] = $id;
            }
            $ids[$family][$key] = $known[$family][$key];
        }
        return $ids;
    }

    public function registeredWorks(array $families): array
    {
        $result = [];
        foreach ($this->works->values as $id => $work) {
            if (!in_array($work['family'], $families, true)) {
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

    public function replace(string $family, array $ids, callable $plan, ?callable $routeTag = null): void
    {
        $this->transactions->transactional(function () use ($family, $ids, $plan, $routeTag): void {
            $cursors = [];
            foreach ($ids as $id) {
                $work = $this->works->values[$id] ?? null;
                if (null === $work || $work['family'] !== $family) {
                    throw new \LogicException('Refresh topology changed.');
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
            $receipts = [];
            $tagged = [];
            $keys = array_map(strval(...), array_keys($new));
            foreach ($ids as $id) {
                foreach ($this->requests->values[$id] ?? [] as $request) {
                    if (null === $request['tag']) {
                        array_push($receipts, ...$request['receipts']);
                        continue;
                    }
                    $key = null === $routeTag ? null : $routeTag($request['tag'], $keys);
                    if (null === $key || !array_key_exists($key, $new)) {
                        throw new \LogicException(
                            'Replacing tagged invalidations requires routing each tag to a successor.',
                        );
                    }
                    $tagged[$key][] = $request;
                }
                unset($this->works->values[$id], $this->requests->values[$id]);
            }
            $receipts = array_values(array_unique($receipts));
            foreach ($new as $key => $cursor) {
                $id = bin2hex(random_bytes(16));
                $this->works->values[$id] = [
                    'family' => $family,
                    'work_key' => (string) $key,
                    'cursor' => $cursor,
                ];
                $this->requests->values[$id] = [
                    ...($tagged[$key] ?? []),
                    ['tag' => null, 'receipts' => $receipts, 'continuation' => false],
                ];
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
        $captures = $this->tracking->activeCaptures();
        foreach ($targets as $target) {
            $id = $target['work'];
            $receipts = [];
            foreach ($captures as $receipt => $families) {
                if (!in_array($this->works->values[$id]['family'], $families, true)) {
                    continue;
                }

                $receipts[] = $receipt;
                $this->receipts->values[$receipt] = $families;
                $this->tracking->record($receipt);
            }
            $this->requests->values[$id][] = [
                'tag' => $target['tag'] ?? null,
                'receipts' => $receipts,
                'continuation' => false,
            ];
        }
    }

    public function invalidateInTransaction(array $targets): void
    {
        if ([] !== $targets && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $this->invalidate($targets);
    }

    /** @param array<array-key, TargetedRefresh|Traversal> $families
     * @param null|callable(string):bool $enabled Read-only filter on eligible work keys, evaluated before opening a batch transaction.
     */
    public function processOne(array $families, ?callable $enabled = null): bool
    {
        $id = array_find_key(
            $this->requests->values,
            fn(array $requests, string|int $id): bool => (
                [] !== $requests
                && isset($families[$this->works->values[$id]['family']])
                && (null === $enabled || $enabled($this->works->values[$id]['work_key']))
            ),
        );
        if (null === $id) {
            return false;
        }

        return $this->transactions->transactional(
            function () use ($families, $id): bool {
                $work = $this->works->values[$id];
                $executor = new RefreshExecutor($this, $work['family'], $work['work_key'], $families[$work['family']]);
                $pending = $this->requests->values[$id];
                $continuing = in_array(true, array_column($pending, 'continuation'), true);
                $first = array_find(
                    $pending,
                    static fn(array $r): bool => !$continuing || $r['continuation'] || null !== $r['tag'],
                );
                assert(null !== $first, 'A nonempty queue always has an eligible request.');
                $requests = [];
                $remaining = [];
                foreach ($pending as $request) {
                    if (
                        count($requests) < 100
                        && $request['continuation'] === $first['continuation']
                        && (null === $request['tag']) === (null === $first['tag'])
                    ) {
                        $requests[] = $request;
                        continue;
                    }
                    $remaining[] = $request;
                }
                unset($this->requests->values[$id]);
                $this->requests->values[$id] = $remaining;
                if (null === $first['tag']) {
                    $progress = $this->pending->isolated(static fn() => $executor->traverse($work['cursor']));
                    $this->works->values[$id]['cursor'] = $progress->cursor;
                    if ($progress->more) {
                        $receipts = [];
                        foreach ($requests as $request) {
                            array_push($receipts, ...$request['receipts']);
                        }
                        $this->requests->values[$id][] = [
                            'tag' => null,
                            'receipts' => array_values(array_unique($receipts)),
                            'continuation' => true,
                        ];
                    }
                } else {
                    /** @var non-empty-list<string> $tags */
                    $tags = array_values(array_unique(array_column($requests, 'tag')));
                    if (
                        $this->pending->isolated(static fn() => $executor->refreshScopes($tags, $work['cursor']))
                        && !in_array(null, array_column($this->requests->values[$id], 'tag'), true)
                    ) {
                        $this->scheduleTraversals([(string) $id]);
                    }
                }
                if ([] === $this->requests->values[$id]) {
                    unset($this->requests->values[$id]);
                }
                return true;
            },
            TransactionMode::JoinOrStart,
        );
    }
}
