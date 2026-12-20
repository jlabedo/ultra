<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use Doctrine\DBAL\Configuration;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class OptimisticAppendTest extends StorageTestCase
{
    #[DataProvider('backends')]
    public function test_append_conditions_guard_the_exact_loaded_query_and_ignore_unrelated_events(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $pair = StreamQuery::forStream(
            new DomainIdentifier('course', 'c1'),
            new DomainIdentifier('student', 's1'),
        )->ofTypes('subscribed');
        $course = StreamQuery::forStream(new DomainIdentifier('course', 'c1'))->ofTypes('subscribed');
        $loadedPair = $store->load($pair)->await();
        $pairCondition = $loadedPair->appendCondition();
        $courseCondition = $store->load($course)->await()->appendCondition();
        static::assertSame($pair, $pairCondition->query);
        static::assertSame($loadedPair->checkpoint, $pairCondition->checkpoint);

        $store->append([
            self::event('subscribed', ['course' => 'other', 'student' => 's1']),
            self::event('unsubscribed', ['course' => 'c1', 'student' => 's1']),
        ]);
        $store->append(
            [self::event('subscribed', ['course' => 'c1', 'student' => 's1'])],
            $courseCondition,
            $pairCondition,
        );
        $currentPair = $store->load($pair)->await()->appendCondition();
        $store->append([self::event('subscribed', ['course' => 'c1', 'student' => 's2'])]);
        $store->append([self::event('subscribed', ['course' => 'c1', 'student' => 's1'])], $currentPair);

        static::assertCount(2, $store->load($pair)->await()->events);
        static::assertCount(3, $store->load($course)->await()->events);
    }

    #[DataProvider('backends')]
    public function test_scoped_alternatives_guard_only_matching_events_in_the_shared_organization(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $org = new DomainIdentifier('org', 'one');
        $query = StreamQuery::anyOf(
            StreamQuery::forStream($org, new DomainIdentifier('product', 'a')),
            StreamQuery::forStream($org, new DomainIdentifier('product', 'b')),
        )->ofTypes('sold');
        $condition = $store->load($query)->await()->appendCondition();
        $store->append([
            self::event('sold', ['org' => 'two', 'product' => 'b']),
            self::event('sold', ['org' => 'one', 'product' => 'c']),
            self::event('returned', ['org' => 'one', 'product' => 'a']),
        ]);
        $store->append([self::event('sold', ['org' => 'one', 'product' => 'b'])], $condition);

        $this->expectException(ConcurrencyException::class);
        $store->append([], $condition);
    }

    #[DataProvider('backends')]
    public function test_every_condition_is_validated_before_any_event_is_inserted(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $course = StreamQuery::forStream(new DomainIdentifier('course', 'c1'))->ofTypes('subscribed');
        $other = StreamQuery::forStream(new DomainIdentifier('course', 'c2'))->ofTypes('subscribed');
        $query = StreamQuery::anyOf($course, $other);
        $old = $store->load($query)->await()->appendCondition();
        $store->append([self::event('subscribed', ['course' => 'c2'])]);
        $fresh = $store->load($course)->await()->appendCondition();

        try {
            $store->append([self::event('subscribed', ['course' => 'c1'])], $fresh, $old);
            static::fail('The stale second condition must reject the complete append.');
        } catch (ConcurrencyException) {
        }
        static::assertSame([], $store->load($course)->await()->events);
        static::assertCount(1, $store->load($query)->await()->events);
    }

    #[DataProvider('backends')]
    public function test_untyped_conditions_reject_new_types_for_the_exact_dimensions(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $query = StreamQuery::forStream(
            new DomainIdentifier('faculty', 'f1'),
            new DomainIdentifier('course', 'c1'),
            new DomainIdentifier('student', 's1'),
        );
        $stale = $store->load($query)->await()->appendCondition();
        $store->append([self::event('new.type', ['faculty' => 'f1', 'course' => 'c1', 'student' => 's1'])]);

        $this->expectException(ConcurrencyException::class);
        $store->append([self::event('other.type', ['faculty' => 'f1', 'course' => 'c1', 'student' => 's1'])], $stale);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function batchedConditionCounts(): iterable
    {
        foreach (self::postgresBackends() as $name => [$backend]) {
            foreach ([0 => 0, 10 => 1, 100 => 1, 257 => 2] as $conditions => $batches) {
                yield "{$name}, {$conditions} non-empty conditions" => [$backend, $conditions, $batches];
            }
        }
    }

    #[DataProvider('postgresBackends')]
    public function test_unguarded_append_locks_and_inserts_the_ordered_batch_in_one_statement(string $backend): void
    {
        $trace = new SqlTrace();
        $store = $this->tracedStore($backend, $trace);
        $trace->clear();
        $store->append([
            self::event('created', ['course' => 'z']),
            self::event('renamed', ['course' => 'a', 'tenant' => 'one']),
            self::event('closed', ['course' => 'z']),
        ]);

        $statements = self::statements($trace);
        static::assertCount(1, $statements);
        static::assertStringContainsString('acquire_multi_xact(', $statements[0]);
        static::assertStringContainsString('INSERT INTO', $statements[0]);
        static::assertSame(
            ['created', 'renamed', 'closed'],
            array_column($store->load(StreamQuery::all())->await()->events, 'eventType'),
        );
    }

    #[DataProvider('batchedConditionCounts')]
    public function test_postgres_checks_append_conditions_in_bounded_batches(
        string $backend,
        int $conditionCount,
        int $batches,
    ): void {
        $trace = new SqlTrace();
        $store = $this->tracedStore($backend, $trace);
        $store->append([
            self::event('subscribed', ['course' => 'target'], ['name' => 'first']),
            self::event('cancelled', ['course' => 'target'], ['name' => 'different type']),
            self::event('subscribed', ['course' => 'target'], ['name' => 'second']),
        ]);
        $target = StreamQuery::forStream(new DomainIdentifier('course', 'target'))->ofTypes('subscribed');
        $conditions = [new AppendCondition(Checkpoint::beginning(), StreamQuery::none())];
        if ($conditionCount > 0) {
            $conditions[] = $store->load($target)->await()->appendCondition();
        }
        for ($index = 1; $index < $conditionCount; ++$index) {
            $query = StreamQuery::forStream(new DomainIdentifier('course', 'other-' . $index));
            $conditions[] = new AppendCondition(Checkpoint::beginning(), $query);
        }
        $trace->clear();

        $store->append([self::event('subscribed', ['course' => 'target'], ['name' => 'appended'])], ...$conditions);

        $statements = self::statements($trace);
        static::assertCount($batches + 2, $statements);
        static::assertStringContainsString('acquire_multi_xact(', $statements[0]);
        foreach (array_slice($statements, 1, $batches) as $statement) {
            static::assertStringStartsWith('SELECT CASE WHEN EXISTS', $statement);
        }
        static::assertStringContainsString('INSERT INTO', $statements[$batches + 1]);
        static::assertSame(
            ['first', 'second', 'appended'],
            array_column(array_column($store->load($target)->await()->events, 'payload'), 'name'),
        );
    }

    #[DataProvider('postgresBackends')]
    public function test_a_stale_append_in_an_outer_transaction_never_consumes_a_sequence(string $backend): void
    {
        $fixture = $this->fixture($backend);
        static::assertNotNull($fixture->connection);
        $db = PostgresTestSupport::sql($fixture->connection);
        $store = PostgresTestSupport::storeForImplementation($db, $fixture->prefix, $backend);
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'one'));
        $stale = $store->load($query)->await()->appendCondition();
        $store->append([self::event('created', ['course' => 'one'])]);

        try {
            $db->atomic(static fn() => $store->append([self::event('rejected', [
                'course' => 'one',
            ])], $stale));
            static::fail('The session must check the condition before inserting.');
        } catch (ConcurrencyException) {
        }

        $store->append([self::event('updated', ['course' => 'one'])]);
        static::assertSame([1, 2], $store->load($query)->await()->sequences);
    }

    #[DataProvider('postgresBackends')]
    public function test_postgres_reports_the_first_stale_condition_across_batches(string $backend): void
    {
        $trace = new SqlTrace();
        $store = $this->tracedStore($backend, $trace);
        $later = StreamQuery::forStream(new DomainIdentifier('course', 'stored first'));
        $first = StreamQuery::forStream(new DomainIdentifier('course', 'guarded first'));
        $fresh = StreamQuery::forStream(new DomainIdentifier('course', 'no events'));
        $store->append([
            self::event('subscribed', ['course' => 'stored first']),
            self::event('subscribed', ['course' => 'guarded first']),
        ]);
        $checkpoint = Checkpoint::beginning();
        $conditions = [];
        for ($index = 0; $index < 256; ++$index) {
            $query = StreamQuery::forStream(new DomainIdentifier('course', 'missing-' . $index));
            $conditions['fresh' . $index] = new AppendCondition($checkpoint, $query);
        }
        $conditions['empty'] = new AppendCondition($checkpoint, StreamQuery::none());
        $conditions['first'] = new AppendCondition($checkpoint, $first);
        $conditions['later'] = new AppendCondition($checkpoint, $later);
        $trace->clear();

        try {
            $store->append([self::event('subscribed', ['course' => 'no events'])], ...$conditions);
            static::fail('The stale condition in the second batch must reject the complete append.');
        } catch (ConcurrencyException $exception) {
            static::assertSame(new ConcurrencyException($first->describe())->getMessage(), $exception->getMessage());
        }

        $statements = self::statements($trace);
        static::assertCount(3, $statements);
        static::assertStringContainsString('acquire_multi_xact(', $statements[0]);
        static::assertStringStartsWith('SELECT CASE WHEN EXISTS', $statements[1]);
        static::assertStringStartsWith('SELECT CASE WHEN EXISTS', $statements[2]);
        static::assertSame([], $store->load($fresh)->await()->events);
    }

    #[DataProvider('globalQueries')]
    public function test_global_reads_cannot_become_append_conditions(StreamQuery $query): void
    {
        $store = $this->store();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Append conditions cannot use global stream queries.');
        $store->load($query)->await()->appendCondition();
    }

    /** @return iterable<string, array{StreamQuery}> */
    public static function globalQueries(): iterable
    {
        yield 'all' => [StreamQuery::all()];
        yield 'typed global' => [StreamQuery::all()->ofTypes('created')];
        yield 'global within branches' => [StreamQuery::anyOf(
            StreamQuery::forStream(new DomainIdentifier('course', 'c1')),
            StreamQuery::all(),
        )];
    }

    private function tracedStore(string $backend, SqlTrace $trace): EventStore
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);

        return $this->fixture($backend, $configuration)->store;
    }

    /** @return list<string> */
    private static function statements(SqlTrace $trace): array
    {
        return array_values(array_filter(
            array_column($trace->entries(), 'sql'),
            static fn(?string $sql): bool => null !== $sql,
        ));
    }
}
