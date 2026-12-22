<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use PHPUnit\Framework\TestCase;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshExecutor;
use Ultra\CacheRefresh\RefreshInstance;
use Ultra\CacheRefresh\RefreshUnitOfWork;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeCursor;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

final class InMemoryCacheRefreshTest extends TestCase
{
    public function test_dependency_readiness_follows_committed_first_completions_only(): void
    {
        $storage = new InMemoryStorage();
        $transactions = new InMemoryTransactionManager($storage);
        $cache = new InMemoryCacheRefresh($storage, $transactions);
        $handler = $this->createStub(Traversal::class);
        $handler->method('traverse')->willReturn(new TraversalResult(null, false));
        $runReport = static fn(): bool => $cache->processOne(['report' => $handler], dependencies: ['report' => [
            'facts',
        ]]);
        $cache->activate('report', 'report', 'all');
        $cache->activate('a', 'facts', 'a');
        $transactions->beginTransaction();
        self::assertTrue($cache->processOne(['facts' => $handler]));
        $transactions->rollBack();
        self::assertFalse($runReport());

        self::assertTrue($cache->processOne(['facts' => $handler]));
        $cache->activate('b', 'facts', 'b', schedule: false);
        $cache->invalidate([['work' => 'a']]);
        self::assertTrue($cache->processOne(['facts' => $handler]));
        self::assertFalse($runReport());

        $transactions->beginTransaction();
        $cache->activate('c', 'facts', 'c');
        $transactions->rollBack();
        $cache->invalidate([['work' => 'b']]);
        self::assertTrue($cache->processOne(['facts' => $handler]));
        self::assertTrue($runReport());
    }

    public function test_the_worker_opens_a_transaction_only_when_it_finds_eligible_work(): void
    {
        $storage = new InMemoryStorage();
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionIsolation')->willReturn(TransactionIsolationLevel::READ_COMMITTED);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $transactions = new InMemoryTransactionManager($storage, new DbalTransactionManager($connection));
        $cache = new InMemoryCacheRefresh($storage, $transactions);
        $work = $this->createMock(Traversal::class);
        $work
            ->expects(self::once())
            ->method('traverse')
            ->with(self::callback(
                static fn(TraversalContext $pass): bool => 'key' === $pass->key && null === $pass->cursor,
            ))
            ->willReturnCallback(static function () use ($transactions): TraversalResult {
                self::assertTrue($transactions->isTransactionActive());

                return new TraversalResult(null, false);
            });

        self::assertFalse($cache->processOne(['family' => $work]));

        $cache->activate('work', 'family', 'key');
        self::assertFalse($cache->processOne(['other' => $work]));
        self::assertFalse($cache->processOne(['family' => $work], static fn(string $key): bool => false));
        self::assertTrue($cache->processOne(['family' => $work]));
        self::assertFalse($cache->processOne(['family' => $work]));
    }

    public function test_a_traversal_is_complete_only_after_its_last_page_retains_a_cursor(): void
    {
        $storage = new InMemoryStorage();
        $cache = new InMemoryCacheRefresh($storage, new InMemoryTransactionManager($storage));
        $handler = $this->createStub(RefreshWork::class);
        $handler->method('traverse')->willReturn(new TraversalResult('page', true), new TraversalResult('', false));
        self::assertFalse($cache->hasCompletedTraversal('work'));
        self::assertFalse($cache->isUpToDate('work'));
        $cache->activate('work', 'family', 'key', schedule: false);
        self::assertFalse($cache->isUpToDate('work'));
        $cache->invalidate([['work' => 'work']]);
        self::assertFalse($cache->hasCompletedTraversal('work'));
        self::assertFalse($cache->isUpToDate('work'));
        self::assertTrue($cache->processOne(['family' => $handler]));
        self::assertFalse($cache->hasCompletedTraversal('work'));
        self::assertFalse($cache->isUpToDate('work'));
        self::assertTrue($cache->processOne(['family' => $handler]));
        self::assertTrue($cache->hasCompletedTraversal('work'));
        self::assertTrue($cache->isUpToDate('work'));
        $handler->method('refreshScopes')->willReturn(new ScopeResult());
        $cache->invalidate([['work' => 'work', 'tag' => 'Alice']]);
        self::assertFalse($cache->isUpToDate('work'));
        self::assertTrue($cache->processOne(['family' => $handler]));
        self::assertTrue($cache->isUpToDate('work'));
        $cache->invalidate([['work' => 'work']]);
        self::assertFalse($cache->isUpToDate('work'));
        self::assertTrue($cache->hasCompletedTraversal('work'));
    }

    public function test_invalid_results_leave_the_request_and_receipt_pending_until_a_valid_retry(): void
    {
        $storage = new InMemoryStorage();
        $cache = new InMemoryCacheRefresh($storage, new InMemoryTransactionManager($storage));
        $cache->activate('work', 'family', 'key', schedule: false);
        $tracking = $cache->tracking();
        $receipt = $tracking->capture(fn() => $cache->invalidate([[
            'work' => 'work',
            'tag' => '1',
        ]]), expect: ['family'])->receipt;
        self::assertNotNull($receipt);
        $handler = $this->createMock(TargetedRefresh::class);
        $entry = new ScopeCursor('1', 'progress');
        $handler
            ->expects(self::exactly(4))
            ->method('refreshScopes')
            ->with(self::equalTo(new ScopeBatch('key', null, [new ScopeCursor('1', null)])))
            ->willReturn(
                new ScopeResult([$entry, new ScopeCursor('01', null)]),
                new ScopeResult([new ScopeCursor('1', null), $entry]),
                new ScopeResult([$entry], scheduleTraversal: true),
                new ScopeResult([$entry]),
            );
        foreach (['unlocked scope', 'Duplicate cursor', 'targeted-only'] as $error) {
            try {
                $cache->processOne(['family' => $handler]);
                self::fail('Invalid cursor updates must fail.');
            } catch (\LogicException $failure) {
                self::assertStringContainsString($error, $failure->getMessage());
            }
            self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        }
        self::assertTrue($cache->processOne(['family' => $handler]));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
    }

    public function test_each_key_resumes_its_own_scope(): void
    {
        $storage = new InMemoryStorage();
        $cache = new InMemoryCacheRefresh($storage, new InMemoryTransactionManager($storage));
        $handler = new ScopeHistory();
        foreach (['a', 'b', 'a', 'b'] as $key) {
            $cache->activate('work-' . $key, 'family', $key, schedule: false);
            $cache->invalidate([['work' => 'work-' . $key, 'tag' => '1'], ['work' => 'work-' . $key, 'tag' => '01']]);
            self::assertTrue($cache->processOne(['family' => $handler]));
        }
        foreach (['a', 'b'] as $key) {
            self::assertSame([['1' => null, '01' => null], ['1' => $key . "\0", '01' => '']], $handler->seen[$key]);
        }
    }

    public function test_a_scope_can_be_deduplicated_in_one_wave_and_invalidated_again_in_the_next(): void
    {
        $storage = new InMemoryStorage();
        $transactions = new InMemoryTransactionManager($storage);
        $cache = new InMemoryCacheRefresh($storage, $transactions);
        $cache->activate('work', 'family', 'key', schedule: false);
        $runner = new UnitOfWork(new RefreshUnitOfWork($cache), $transactions);
        $queue = $cache->pending();
        $handler = $this->createMock(TargetedRefresh::class);
        $executor = new RefreshExecutor($cache, new RefreshInstance('family', 'key', 'work'), $handler);
        $seen = [];
        $handler
            ->expects(self::exactly(2))
            ->method('refreshScopes')
            ->willReturnCallback(static function (ScopeBatch $batch) use ($queue, $executor, &$seen): ScopeResult {
                $seen[] = $batch->scopes;
                if (1 === count($seen)) {
                    $queue->afterWrites(static fn() => $queue->enqueue('work', ['x'], $executor));
                }
                return new ScopeResult([new ScopeCursor('x', 'first')]);
            });
        $runner->run(static function () use ($queue, $executor): void {
            $queue->enqueue('work', ['x', 'x'], $executor);
            $queue->afterWrites(static fn() => $queue->enqueue('work', ['x', 'y'], $executor));
        });
        self::assertEquals(
            [
                [new ScopeCursor('x', null), new ScopeCursor('y', null)],
                [new ScopeCursor('x', 'first')],
            ],
            $seen,
        );
        self::assertFalse($queue->hasPendingChanges());
    }

    public function test_a_cycle_aborts_the_whole_worker_batch_and_discards_all_waves(): void
    {
        $storage = new InMemoryStorage();
        $cache = new InMemoryCacheRefresh($storage, new InMemoryTransactionManager($storage));
        $cache->activate('work', 'family', 'key', schedule: false);
        $cache->invalidate([['work' => 'work', 'tag' => 'x']]);
        $handler = $this->createMock(TargetedRefresh::class);
        $executor = new RefreshExecutor($cache, new RefreshInstance('family', 'key', 'work'), $handler);
        $handler
            ->method('refreshScopes')
            ->willReturnCallback(static function () use ($cache, $executor): ScopeResult {
                $cache->pending()->enqueue('work', ['x'], $executor);
                return new ScopeResult([new ScopeCursor('x', 'partial')]);
            });
        try {
            $cache->processOne(['family' => $handler]);
            self::fail('A cycle must not commit partial progress.');
        } catch (\LogicException $failure) {
            self::assertStringContainsString('cyclic invalidations', $failure->getMessage());
        }
        self::assertFalse($cache->pending()->hasPendingChanges());
        $retry = $this->createMock(TargetedRefresh::class);
        $retry
            ->expects(self::once())
            ->method('refreshScopes')
            ->with(self::equalTo(new ScopeBatch('key', null, [new ScopeCursor('x', null)])))
            ->willReturn(new ScopeResult());
        self::assertTrue($cache->processOne(['family' => $retry]));
        self::assertFalse($cache->processOne(['family' => $retry]));
    }
}
