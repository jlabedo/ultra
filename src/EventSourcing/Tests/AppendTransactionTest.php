<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\StorageTestCase;

/** @internal */
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class AppendTransactionTest extends StorageTestCase
{
    #[DataProvider('postgresBackends')]
    public function test_a_stale_second_batch_preserves_the_callers_transaction_and_next_sequence(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $store = $fixture->store;
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $stale = $store->load($query)->await()->appendCondition();
        $connection = $fixture->connection;
        $connection->beginTransaction();
        try {
            $store->append([self::event('created', ['course' => 'c1'])], $stale);
            $fresh = $store->load($query)->await()->appendCondition();
            $conditions = array_fill(0, 256, $fresh);
            $conditions[] = $stale;
            try {
                $store->append([self::event('rejected', ['course' => 'c1'])], ...$conditions);
                static::fail('The stale condition in the second batch must reject the append.');
            } catch (ConcurrencyException) {
                static::assertTrue($connection->isTransactionActive());
            }

            $store->append([self::event('renamed', ['course' => 'c1'])], $fresh);
            $result = $store->load($query)->await();
            static::assertSame([1, 2], $result->sequences);
            static::assertSame(['created', 'renamed'], array_column($result->events, 'eventType'));
        } finally {
            $connection->rollBack();
        }
        static::assertSame([], $store->load($query)->await()->events);
    }

    #[DataProvider('postgresBackends')]
    public function test_append_joins_the_callers_transaction_and_rollback_removes_the_complete_batch(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $connection = $fixture->connection;
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $connection->beginTransaction();
        $fixture->store->append([
            self::event('created', ['course' => 'c1']),
            self::event('renamed', ['course' => 'c1']),
        ]);
        static::assertTrue($connection->isTransactionActive());
        $own = $fixture->store->load($query, batchSize: 1)->await();
        static::assertSame([1], $own->sequences);
        static::assertSame([1], $fixture->store->load($query, to: $own->checkpoint)->await()->sequences);
        static::assertSame([2], $fixture->store->load($query, from: $own->checkpoint)->await()->sequences);
        static::assertCount(2, $fixture->store->load($query)->await()->events);
        $connection->rollBack();
        static::assertSame([], $fixture->store->load($query)->await()->events);
        $fixture->store->append([self::event('created', ['course' => 'c1'])]);
        static::assertFalse($connection->isTransactionActive());
        static::assertCount(1, $fixture->store->load($query)->await()->events);
        try {
            $fixture->store->append([
                self::event('renamed', ['course' => 'c1']),
                self::event('renamed', ['course' => 'c1'], ['invalid' => NAN]),
            ]);
            static::fail('Encoding failure must reject the entire append and close its own transaction.');
        } catch (\JsonException) {
        }
        static::assertFalse($connection->isTransactionActive());
        static::assertCount(1, $fixture->store->load($query)->await()->events);
    }
}
