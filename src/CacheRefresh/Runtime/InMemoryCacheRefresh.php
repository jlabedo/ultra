<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/**
 * Single-process backend. Pending work and cursor participate in the storage transaction.
 * @phpstan-type Work array{family:string, work_key:string, cursor:?string, initial:InitialTraversal}
 * @phpstan-type Request array{tag: ?string, receipts: list<string>, continuation: bool}
 */
final readonly class InMemoryCacheRefresh implements CacheRefresh
{
    /** @var InMemoryArray<array<array-key,Work>> */
    private InMemoryArray $works;
    /** Missing families have no registered instance. Zero means all have finished.
     * @var InMemoryArray<array<array-key,int>>
     */
    private InMemoryArray $unfinished;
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
        /** @var array<array-key,Work> $works */
        $works = [];
        /** @var array<array-key,list<Request>> $requests */
        $requests = [];
        /** @var array<array-key, array<array-key, string>> $tagCursors */
        $tagCursors = [];
        $this->works = $storage->array(self::class . '.works', $works);
        /** @var array<array-key,int> $unfinished */
        $unfinished = [];
        $this->unfinished = $storage->array(self::class . '.unfinished', $unfinished);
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
            'initial' => InitialTraversal::Unstarted,
        ];
        $this->unfinished->values[$family] = ($this->unfinished->values[$family] ?? 0) + 1;
        if ($schedule) {
            $this->invalidate([['work' => $id]]);
        }
        return true;
    }

    public function isUpToDate(string $id): bool
    {
        return isset($this->works->values[$id]['cursor']) && [] === ($this->requests->values[$id] ?? []);
    }

    public function hasCompletedTraversal(string $id): bool
    {
        return isset($this->works->values[$id]['cursor']) && !$this->hasContinuation($id);
    }

    private function hasContinuation(string $id): bool
    {
        return array_any(
            $this->requests->values[$id] ?? [],
            static fn(array $request): bool => $request['continuation'],
        );
    }

    public function loadCursor(string $id): ?string
    {
        $work = $this->works->values[$id] ?? throw new \LogicException('The refresh work is not registered: ' . $id);
        return $work['cursor'];
    }

    public function loadCursors(string $id, array $tags): array
    {
        return [$this->loadCursor($id), $this->tagCursors($id, $tags)];
    }

    public function lockTags(array $targets): void
    {
        if ([] !== $targets && !$this->transactions->isTransactionActive()) {
            throw new \LogicException('Tag locks require an active transaction.');
        }
    }

    public function tagCursors(string $work, array $tags): array
    {
        return array_intersect_key($this->tagCursors->values[$work] ?? [], array_flip($tags));
    }

    public function saveTagCursors(string $work, array $cursors): void
    {
        if ([] === $cursors) {
            return;
        }
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Saving tag cursors requires an active transaction.');
        }
        foreach ($cursors as $tag => $cursor) {
            if (null === $cursor) {
                unset($this->tagCursors->values[$work][$tag]);
                continue;
            }
            $this->tagCursors->values[$work][$tag] = $cursor;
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

    public function ensureWorks(array $instances, array $locks = []): array
    {
        if (!$this->transactions->isTransactionActive()) {
            throw new \LogicException('Registering refresh instances requires an active transaction.');
        }
        $created = [];
        foreach ($instances as $instance) {
            if (!$this->activate($instance->id, $instance->family, $instance->key, schedule: false)) {
                continue;
            }
            $created[$instance->id] = true;
        }
        $this->lockTags($locks);
        return $created;
    }

    public function coverByInitialTraversal(array $instances): array
    {
        $this->ensureWorks($instances);
        $covered = [];
        foreach ($instances as $instance) {
            $id = $instance->id;
            if (!$this->works->values[$id]['initial']->awaitsFirstBatch()) {
                continue;
            }
            $this->works->values[$id]['initial'] = InitialTraversal::Coalescing;
            $covered[$id] = true;
            $index = array_search(null, array_column($this->requests->values[$id] ?? [], 'tag'), true);
            if (false === $index) {
                $this->invalidate([['work' => $id]]);
                continue;
            }
            $captured = $this->captureReceipts($id);
            if ([] === $captured) {
                continue;
            }
            $receipts = $this->requests->values[$id][$index]['receipts'];
            $this->requests->values[$id][$index]['receipts'] = array_values(array_unique([
                ...$receipts,
                ...$captured,
            ]));
        }
        return $covered;
    }

    /** @return list<string> */
    private function captureReceipts(string $id): array
    {
        $receipts = [];
        foreach ($this->tracking->activeCaptures() as $receipt => $families) {
            if (!in_array($this->works->values[$id]['family'], $families, true)) {
                continue;
            }
            $receipts[] = $receipt;
            $this->receipts->values[$receipt] = $families;
            $this->tracking->record($receipt);
        }
        return $receipts;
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
            $receipts = $this->captureReceipts($id);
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
     * @param array<array-key, list<string>> $dependencies
     * @param null|callable(string):bool $enabled Read-only filter on eligible work keys, evaluated before opening a batch transaction.
     */
    public function processOne(array $families, ?callable $enabled = null, array $dependencies = []): bool
    {
        $id = array_find_key($this->requests->values, function (array $requests, string|int $id) use (
            $families,
            $enabled,
            $dependencies,
        ): bool {
            $work = $this->works->values[$id];
            $family = $work['family'];
            if ([] === $requests || !isset($families[$family])) {
                return false;
            }
            if (isset($dependencies[$family]) && $work['initial']->awaitsFirstBatch()) {
                foreach ($dependencies[$family] as $source) {
                    if (0 !== ($this->unfinished->values[$source] ?? null)) {
                        return false;
                    }
                }
            }
            return null === $enabled || $enabled($work['work_key']);
        });
        if (null === $id) {
            return false;
        }

        return $this->transactions->transactional(
            function () use ($families, $id, $dependencies): bool {
                $work = $this->works->values[$id];
                $executor = new RefreshExecutor(
                    $this,
                    new RefreshInstance($work['family'], $work['work_key'], (string) $id),
                    $families[$work['family']],
                );
                $pending = $this->requests->values[$id];
                $continuing = $this->hasContinuation((string) $id);
                $initial = $work['initial']->defersCorrections();
                $first = array_find($pending, static fn(array $r): bool => $initial
                    ? null === $r['tag'] && $continuing === $r['continuation']
                    : !$continuing || $r['continuation'] || null !== $r['tag']);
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
                    $this->works->values[$id]['initial'] = $work['initial']->start();
                    $progress = $this->pending->isolated(static fn() => $executor->traverse($work['cursor']));
                    $this->works->values[$id]['cursor'] = $progress->cursor;
                    if (!$progress->more && InitialTraversal::Completed !== $work['initial']) {
                        $this->works->values[$id]['initial'] = InitialTraversal::Completed;
                        --$this->unfinished->values[$work['family']];
                    }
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
                    if (InitialTraversal::Unstarted === $work['initial'] && isset($dependencies[$work['family']])) {
                        $this->works->values[$id]['initial'] = InitialTraversal::BatchStarted;
                    }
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
