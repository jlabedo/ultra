<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamRead;
use Ultra\EventStore\Tests\Support\RecordingEventStore;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\Testing\PostgresTestSupport;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class BufferedEventsTest extends StorageTestCase
{
    #[DataProvider('postgresBackends')]
    public function test_pipeline_reads_use_the_pending_events_at_submission(string $backend): void
    {
        $fixture = $this->fixture($backend);
        static::assertNotNull($fixture->connection);
        $db = PostgresTestSupport::sql($fixture->connection);
        $store = new EventStoreUnitOfWork(PostgresTestSupport::storeForImplementation($db, $fixture->prefix, $backend));
        $query = StreamQuery::all();
        $store->append([self::event('first', ['course' => 'one'])]);
        $first = $store->load($query);
        $store->append([self::event('second', ['course' => 'one'])]);
        $both = $store->loadMany(['one' => new StreamRead($query), 'two' => new StreamRead($query)]);
        $store->clear();
        static::assertSame(['first', 'second'], array_column($both->await()['two']->events, 'eventType'));
        static::assertSame(['first'], array_column($first->await()->events, 'eventType'));
        static::assertSame([], $store->load($query)->await()->events);
    }

    public function test_reads_overlay_matching_pending_events_while_checkpoints_and_replay_stay_persisted(): void
    {
        $store = $this->store();
        $uow = new EventStoreUnitOfWork($store);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'))->ofTypes('created');
        $store->append([self::event('created', ['course' => 'c1'], ['name' => 'persisted'])]);
        $persisted = $store->load($query)->await();
        $uow->append([
            self::event('created', ['course' => 'other'], ['name' => 'other course']),
            self::event('renamed', ['course' => 'c1'], ['name' => 'other type']),
            self::event('created', ['course' => 'c1'], ['name' => 'pending']),
            self::event('created', ['course' => 'c1'], ['name' => 'next pending']),
        ]);

        $visible = $uow->load($query)->await();
        static::assertSame(
            ['persisted', 'pending', 'next pending'],
            array_column(array_column($visible->events, 'payload'), 'name'),
        );
        static::assertFalse($visible->hasMore);
        static::assertSame([$persisted->sequences[0], null, null], $visible->sequences);
        static::assertSame(
            ['persisted'],
            array_column(array_column($store->load($query)->await()->events, 'payload'), 'name'),
        );
        static::assertEquals($persisted->checkpoint, $visible->checkpoint);
        static::assertEquals($persisted->appendCondition(), $visible->appendCondition());
        static::assertSame(
            ['pending', 'next pending'],
            array_column(
                array_column($uow->load($query, from: $persisted->checkpoint)->await()->events, 'payload'),
                'name',
            ),
        );
        $replay = $uow->load($query, to: $persisted->checkpoint)->await();
        static::assertSame(['persisted'], array_column(array_column($replay->events, 'payload'), 'name'));
        static::assertSame($persisted->sequences, $replay->sequences);
        static::assertFalse($replay->hasMore);
        static::assertSame([], $uow->load(StreamQuery::none())->await()->events);
    }

    #[DataProvider('backends')]
    public function test_pending_events_join_only_the_finished_streams_in_a_multi_read(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $store->append([
            self::event('A', ['course' => '1']),
            self::event('B', ['course' => '2']),
            self::event('A', ['course' => '1']),
        ]);
        $history = $store->load(StreamQuery::all())->await();
        $buffer = new EventStoreUnitOfWork($store);
        $buffer->append([self::event('A', ['course' => '1']), self::event('B', ['course' => '2'])]);
        $pages = $buffer
            ->loadMany([
                'a' => new StreamRead(StreamQuery::all()->ofTypes('A')),
                'b' => new StreamRead(StreamQuery::all()->ofTypes('B')),
            ], batchSize: 1)
            ->await();
        static::assertTrue($pages['a']->hasMore);
        static::assertSame([$history->sequences[0]], $pages['a']->sequences);
        static::assertFalse($pages['b']->hasMore);
        static::assertSame([$history->sequences[1], null], $pages['b']->sequences);
        $first = $buffer->load($pages['a']->baseQuery, batchSize: 1);
        $second = $buffer->load($pages['b']->baseQuery);
        $bounded = $buffer->load($pages['b']->baseQuery, to: $pages['b']->checkpoint);
        static::assertSame([$history->sequences[1]], $bounded->await()->sequences);
        static::assertSame($pages['a']->sequences, $first->await()->sequences);
        static::assertTrue($first->await()->hasMore);
        static::assertSame($pages['b']->sequences, $second->await()->sequences);
        static::assertSame($second->await(), $second->await());

        $finished = $pages['b'];
        $replay = $store->load($finished->baseQuery, to: $finished->checkpoint)->await();
        static::assertSame([$history->sequences[1]], $replay->sequences);
        static::assertSame([], $store->load($finished->baseQuery, from: $finished->checkpoint)->await()->events);
        if ('memory' !== $backend) {
            static::assertSame([$replay->transactionIds[0], null], $finished->transactionIds);
        }
    }

    #[DataProvider('persistedHistories')]
    public function test_pending_events_are_added_only_to_the_last_page_even_when_it_exceeds_the_batch_size(int $persistedCount): void
    {
        $store = $this->store();
        $uow = new EventStoreUnitOfWork($store);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $persistedNames = [];
        for ($i = 1; $i <= $persistedCount; ++$i) {
            $persistedNames[] = $name = 'persisted-' . $i;
            $store->append([self::event('created', ['course' => 'c1'], ['name' => $name])]);
        }
        $checkpoint = $store->load($query)->await()->checkpoint;
        $pendingNames = ['pending-1', 'pending-2', 'pending-3'];
        $uow->append(array_map(static fn(string $name) => self::event(
            'created',
            ['course' => 'c1'],
            ['name' => $name],
        ), $pendingNames));

        $from = null;
        for ($offset = 0; $offset <= $persistedCount; $offset += 2) {
            $page = $uow->load($query, from: $from, batchSize: 2)->await();
            $hasMore = ($offset + 2) < $persistedCount;
            $expectedNames = array_slice($persistedNames, $offset, 2);
            if (!$hasMore) {
                array_push($expectedNames, ...$pendingNames);
            }

            static::assertSame($expectedNames, array_column(array_column($page->events, 'payload'), 'name'));
            static::assertSame($hasMore, $page->hasMore);
            $from = $page->checkpoint;
            if (!$hasMore) {
                break;
            }
        }

        static::assertEquals($checkpoint, $page->checkpoint);
        static::assertGreaterThan(2, count($page->events));
    }

    /** @return iterable<string, array{int}> */
    public static function persistedHistories(): iterable
    {
        yield 'empty persisted stream' => [0];
        yield 'partial first page' => [1];
        yield 'full first page' => [2];
        yield 'partial second page' => [3];
        yield 'full second page' => [4];
    }

    #[DataProvider('backends')]
    public function test_flush_checks_conditions_even_without_events_to_insert(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $uow = new EventStoreUnitOfWork($store);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $condition = $uow->load($query)->await()->appendCondition();
        $uow->append([], $condition);
        static::assertTrue($uow->hasPendingChanges());
        $uow->flush();
        static::assertFalse($uow->hasPendingChanges());
        static::assertSame([], $store->load(StreamQuery::all())->await()->events);

        $uow->append([], $condition);
        $store->append([self::event('created', ['course' => 'c1'])]);
        $this->expectException(ConcurrencyException::class);
        $uow->flush();
    }

    #[DataProvider('backends')]
    public function test_dependent_buffered_appends_flush_once_in_order_with_their_original_conditions(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $recording = new RecordingEventStore($fixture->store);
        $uow = new EventStoreUnitOfWork($recording);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $first = self::event('created', ['course' => 'c1'], ['name' => 'first']);
        $second = self::event('renamed', ['course' => 'c1'], ['name' => 'second']);
        $firstCondition = $uow->load($query)->await()->appendCondition();
        static::assertFalse($uow->hasPendingChanges());
        $uow->flush();
        $uow->append([]);
        static::assertFalse($uow->hasPendingChanges());
        static::assertSame([], $recording->appendCalls);
        $uow->append([$first], $firstCondition);
        $secondCondition = $uow->load($query)->await()->appendCondition();
        $uow->append([$second], $secondCondition);
        static::assertTrue($uow->hasPendingChanges());
        static::assertEquals($firstCondition->checkpoint, $secondCondition->checkpoint);

        $fixture->connection?->beginTransaction();
        $uow->flush();
        $uow->flush();
        $fixture->connection?->commit();

        static::assertSame(
            [['events' => [$first, $second], 'appendConditions' => [$firstCondition, $secondCondition]]],
            $recording->appendCalls,
        );
        static::assertSame(
            ['first', 'second'],
            array_column(array_column($fixture->store->load($query)->await()->events, 'payload'), 'name'),
        );
        static::assertFalse($uow->hasPendingChanges());
        $uow->flush();
        static::assertCount(1, $recording->appendCalls);
        // Successful flush consumes conditions as well as events, including stale snapshots.
        $uow->append([self::event('archived', ['course' => 'c1'])]);
        $uow->flush();
        static::assertSame([], $recording->appendCalls[1]['appendConditions']);
        static::assertCount(3, $uow->load($query)->await()->events);
        static::assertFalse($uow->hasPendingChanges());
    }

    public function test_clear_discards_buffered_work_after_a_failed_flush(): void
    {
        $store = $this->store();
        $uow = new EventStoreUnitOfWork($store);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $uow->append([self::event(
            'created',
            ['course' => 'c1'],
            ['name' => 'pending'],
        )], $uow->load($query)->await()->appendCondition());
        $store->append([self::event('created', ['course' => 'c1'], ['name' => 'concurrent'])]);

        try {
            $uow->flush();
            static::fail('A stale condition must reach the wrapped store.');
        } catch (ConcurrencyException) {
        }
        static::assertTrue($uow->hasPendingChanges());
        $uow->clear();
        $uow->flush();
        static::assertFalse($uow->hasPendingChanges());
        static::assertSame(
            ['concurrent'],
            array_column(array_column($uow->load($query)->await()->events, 'payload'), 'name'),
        );
    }
}
