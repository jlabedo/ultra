<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use PHPUnit\Framework\TestCase;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Transaction\DbalTransactionManager;

final class InMemoryCacheRefreshTest extends TestCase
{
    public function test_the_worker_opens_a_transaction_only_when_it_finds_eligible_work(): void
    {
        $storage = new InMemoryStorage();
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionIsolation')->willReturn(TransactionIsolationLevel::READ_COMMITTED);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $transactions = new InMemoryTransactionManager($storage, new DbalTransactionManager($connection));
        $cache = new InMemoryCacheRefresh($storage, $transactions);
        $work = $this->createMock(RefreshWork::class);
        $work
            ->expects(self::once())
            ->method('refresh')
            ->with('key', null)
            ->willReturnCallback(static function () use ($transactions): RefreshProgress {
                self::assertTrue($transactions->isTransactionActive());

                return new RefreshProgress(null, false);
            });

        self::assertFalse($cache->processOne(['family' => $work]));

        $cache->activate('work', 'family', 'key');
        self::assertFalse($cache->processOne(['other' => $work]));
        self::assertFalse($cache->processOne(['family' => $work], static fn(string $key): bool => false));
        self::assertTrue($cache->processOne(['family' => $work]));
        self::assertFalse($cache->processOne(['family' => $work]));
    }
}
