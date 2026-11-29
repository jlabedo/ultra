<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork\Tests;

use PHPUnit\Framework\TestCase;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Transaction\TransactionMode;

final class InMemoryStorageTest extends TestCase
{
    public function test_one_memory_transaction_restores_existing_and_lazily_created_data(): void
    {
        $storage = new InMemoryStorage();
        $transactions = new InMemoryTransactionManager($storage);
        $events = $storage->array('events', ['committed']);
        $failure = new \RuntimeException('Interrupted flush');

        try {
            $transactions->transactional(static function () use ($transactions, $storage, $events, $failure): void {
                $events->values[] = 'rolled back';
                $transactions->transactional(static function () use ($storage, $failure): never {
                    $storage->array('outbox', [])->values[] = 'rolled back';
                    throw $failure;
                }, TransactionMode::JoinOrStart);
            });
            self::fail('The flush failure must propagate.');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertFalse($transactions->isTransactionActive());
        self::assertSame(['committed'], $events->values);
        $outbox = $storage->array('outbox', []);
        self::assertSame([], $outbox->values);

        $transactions->transactional(static function () use ($events, $outbox): void {
            $events->values[] = 'retry';
            $outbox->values[] = 'retry';
        });
        self::assertSame(['committed', 'retry'], $events->values);
        self::assertSame(['retry'], $outbox->values);
    }
}
