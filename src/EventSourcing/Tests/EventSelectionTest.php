<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use Doctrine\DBAL\Configuration;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamQueryBranch;
use Ultra\EventStore\StreamRead;
use Ultra\EventStore\Tests\Support\MutableDomainId;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\EventStore_Postgres\PostgresEventStoreArray;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class EventSelectionTest extends StorageTestCase
{
    #[DataProvider('backends')]
    public function test_dimension_filters_compose_with_identifiers_and_branch_local_types(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $store->append([
            self::event('created', ['course' => 'course-54', 'tenant' => 'one'], ['slot' => 1]),
            self::event('created', ['course' => 'course-54', 'tenant' => 'two'], ['slot' => 2]),
            self::event('created', ['tenant' => 'one'], ['slot' => 3]),
            self::event('renamed', ['tenant' => 'one'], ['slot' => 4]),
            self::event('renamed', ['course' => 'course-252', 'tenant' => 'two'], ['slot' => 5]),
        ]);
        $query = StreamQuery::anyOf(new StreamQuery([
            new StreamQueryBranch(['tenant' => 'one'], ['created'], 'course'),
        ]), StreamQuery::forDimension('course')->ofTypes('renamed'));

        static::assertSame([1, 5], array_column(array_column($store->load($query)->events, 'payload'), 'slot'));
        static::assertSame(
            [1, 2, 5],
            array_column(array_column($store->load(StreamQuery::forDimension('course'))->events, 'payload'), 'slot'),
        );
    }

    #[DataProvider('identifierDimensions')]
    public function test_dimension_queries_preserve_empty_and_escaped_utf8_identifiers(
        string $backend,
        string $dimension,
    ): void {
        $store = $this->fixture($backend)->store;
        $values = ['', "été'\\", '000123'];
        $store->append(array_map(static fn(string $value) => self::event(domainIds: [$dimension => $value], payload: [
            'id' => $value,
        ]), $values));
        $store->append([self::event(domainIds: ['student' => 'one'], payload: ['id' => 'missing'])]);

        $selected = StreamQuery::anyOf(
            StreamQuery::forStream(new DomainIdentifier($dimension, $values[1])),
            StreamQuery::forStream(new DomainIdentifier($dimension, $values[2])),
        );
        static::assertSame(
            array_slice($values, 1),
            array_column(array_column($store->load($selected)->events, 'payload'), 'id'),
        );

        $query = StreamQuery::forDimension($dimension);
        static::assertSame(
            $dimension,
            json_decode($query->describe(), true, flags: JSON_THROW_ON_ERROR)['branches'][0]['requiredDimension'],
        );
        $result = $store->load($query);
        static::assertSame($values, array_column(array_column($result->events, 'payload'), 'id'));

        $this->expectException(\InvalidArgumentException::class);
        $result->appendCondition();
    }

    /** @return iterable<string, array{string, string}> */
    public static function identifierDimensions(): iterable
    {
        foreach (self::backends() as $backend => [$implementation]) {
            yield $backend . ' escaped UTF-8 dimension' => [$implementation, "coursé'\\"];
            yield $backend . ' numeric dimension' => [$implementation, '0'];
        }
    }

    #[DataProvider('backends')]
    public function test_stringable_identifiers_capture_strings_and_select_the_same_stream(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $uuid = Uuid::fromString('12345678-1234-4234-8234-123456789abc');
        $studentId = new MutableDomainId('student-1');
        $identifier = new DomainIdentifier('student', $studentId);
        $query = StreamQuery::forStream(new DomainIdentifier('course', $uuid), $identifier);
        $studentId->value = 'student-2';
        $store->append([
            self::event('subscribed', ['course' => (string) $uuid, 'student' => 'student-1']),
            self::event('subscribed', ['course' => (string) $uuid, 'student' => 'student-2']),
        ]);

        static::assertSame('student-1', $identifier->value);
        static::assertSame(['student' => 'student-1'], $identifier->toMap());
        static::assertSame(
            [
                'course' => (string) $uuid,
                'student' => 'student-1',
            ],
            $query->branches[0]->domainIdentifiers,
        );
        $events = $store->load($query)->events;
        static::assertCount(1, $events);
        static::assertSame(['course' => (string) $uuid, 'student' => 'student-1'], $events[0]->domainIds);
    }

    #[DataProvider('backends')]
    public function test_empty_and_global_queries_keep_their_distinct_meanings(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        static::assertSame([], $store->load(StreamQuery::none())->events);
        $store->append([
            self::event('course.created', ['course' => 'c1']),
            self::event('student.subscribed', ['student' => 's1']),
        ]);

        static::assertSame([], $store->load(StreamQuery::none())->events);
        static::assertSame([], $store->load(StreamQuery::forStream())->events);
        static::assertSame(
            ['course.created', 'student.subscribed'],
            array_column($store->load(StreamQuery::all())->events, 'eventType'),
        );
        static::assertSame(
            ['course.created'],
            array_column($store->load(StreamQuery::all()->ofTypes('course.created'))->events, 'eventType'),
        );
        static::assertSame(
            ['course.created', 'student.subscribed'],
            array_column(
                $store->load(new StreamQuery([
                    new StreamQueryBranch([]),
                    new StreamQueryBranch(['course' => 'c1']),
                ]))->events,
                'eventType',
            ),
        );
    }

    #[DataProvider('backends')]
    public function test_identifiers_are_conjunctive_and_types_belong_to_their_own_or_branch(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $store->append([
            self::event('subscribed', ['faculty' => 'f1', 'course' => 'c1', 'student' => 's1'], ['slot' => 1]),
            self::event('unsubscribed', ['faculty' => 'f1', 'course' => 'c1', 'student' => 's1'], ['slot' => 2]),
            self::event('subscribed', ['faculty' => 'f1', 'course' => 'c1', 'student' => 's2'], ['slot' => 3]),
            self::event('subscribed', ['faculty' => 'f2', 'course' => 'c1', 'student' => 's1'], ['slot' => 4]),
            self::event('subscribed', ['course' => 'c1'], ['slot' => 5]),
            self::event('unsubscribed', ['faculty' => 'f1', 'course' => 'c2', 'student' => 's1'], ['slot' => 6]),
        ]);
        $pair = StreamQuery::forStream(new DomainIdentifier('course', 'c1'), new DomainIdentifier('student', 's1'));
        $triple = StreamQuery::forStream(
            new DomainIdentifier('student', 's1'),
            new DomainIdentifier('faculty', 'f1'),
            new DomainIdentifier('course', 'c1'),
        );
        $other = StreamQuery::forStream(new DomainIdentifier('course', 'c2'))->ofTypes('unsubscribed');

        $courses = StreamQuery::anyOf(
            StreamQuery::forStream(new DomainIdentifier('course', 'c1'))->ofTypes('subscribed'),
            $other,
        );
        static::assertSame(
            [1, 3, 4, 5, 6],
            array_column(array_column($store->load($courses)->events, 'payload'), 'slot'),
        );
        static::assertSame(
            [2, 6],
            array_column(array_column($store->load($courses->ofTypes('unsubscribed'))->events, 'payload'), 'slot'),
        );

        static::assertSame([1, 2, 4], array_column(array_column($store->load($pair)->events, 'payload'), 'slot'));
        static::assertSame([1, 2], array_column(array_column($store->load($triple)->events, 'payload'), 'slot'));
        static::assertSame(
            [1],
            array_column(array_column($store->load($triple->ofTypes('subscribed'))->events, 'payload'), 'slot'),
        );
        $query = StreamQuery::anyOf(
            $pair->ofTypes('subscribed'),
            StreamQuery::anyOf($other, $triple->ofTypes('subscribed')),
        );
        static::assertSame([1, 4, 6], array_column(array_column($store->load($query)->events, 'payload'), 'slot'));
        static::assertSame(
            [1, 2, 4, 6],
            array_column(
                array_column($store->load($query->ofTypes('subscribed', 'unsubscribed'))->events, 'payload'),
                'slot',
            ),
        );
    }

    #[DataProvider('backends')]
    public function test_scoped_alternatives_preserve_exact_values_order_and_branch_correlations(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $escaped = 'élément,{"\\}';
        $ids = static fn(string $value, string $org = '1'): array => ['org' => $org, 'sku' => $value, 'zone' => 'eu'];
        $store->append([
            self::event('sold', $ids('NULL', '01'), ['slot' => 1]),
            self::event('sold', $ids(''), ['slot' => 2]),
            self::event('sold', $ids($escaped), ['slot' => 3]),
            self::event('sold', $ids($escaped, '01'), ['slot' => 4]),
            self::event('sold', $ids('NULL'), ['slot' => 5]),
            self::event('sold', ['org' => '1', 'sku' => 'NULL'], ['slot' => 6]),
            self::event('returned', $ids('NULL'), ['slot' => 7]),
        ]);
        $empty = new StreamQueryBranch($ids(''), ['sold']);
        $special = new StreamQueryBranch($ids($escaped), ['sold']);
        $literal = new StreamQueryBranch($ids('NULL'), ['sold']);
        $query = new StreamQuery([$empty, $empty, $special, $literal]);
        $result = $store->load($query);
        static::assertSame([2, 3, 5], array_column(array_column($result->events, 'payload'), 'slot'));
        $first = $store->load($query, to: $result->checkpoint, batchSize: 2);
        static::assertTrue($first->hasMore);
        static::assertEquals([$result->events[2]], $store->load($query, from: $first->checkpoint)->events);

        $mixed = [$special, new StreamQueryBranch($ids('NULL', '01'), ['sold'])];
        $events = $store->load(new StreamQuery($mixed))->events;
        static::assertSame([1, 3], array_column(array_column($events, 'payload'), 'slot'));
        $reads = array_map(
            static fn(StreamQueryBranch $branch): StreamRead => new StreamRead(new StreamQuery([$branch])),
            $mixed,
        );
        $pages = $store->loadMany($reads);
        static::assertEquals([$events[1]], $pages[0]->events);
        static::assertEquals([$events[0]], $pages[1]->events);
    }

    public function test_array_keys_and_values_cannot_collide_at_the_separator(): void
    {
        $store = $this->fixture('array')->store;
        $ids = ['a=b' => 'c=d', 'a%3Db' => '%3D'];
        $store->append([self::event(domainIds: ['a' => 'b=c=d']), self::event(domainIds: $ids)]);
        $result = $store->load(StreamQuery::forStream(new DomainIdentifier('a=b', 'c=d')));
        static::assertSame([2], $result->sequences);
        static::assertSame($ids, $result->events[0]->domainIds);
        static::assertSame([2], $store->load(StreamQuery::forDimension('a=b'))->sequences);
    }

    public function test_gin_filters_scopes_outside_containment_for_single_and_grouped_reads(): void
    {
        $trace = new SqlTrace();
        $config = new Configuration();
        $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $fixture = $this->fixture('array', $config);
        static::assertNotNull($fixture->connection);
        $store = new PostgresEventStoreArray($fixture->connection, $fixture->prefix, scopeKeys: ['org']);
        $store->append([
            self::event('sold', ['org' => 'two', 'product' => '1']),
            self::event('sold', ['product' => '1']),
            self::event('sold', ['org' => 'one', 'product' => '1']),
            self::event('other', ['org' => 'one', 'product' => '1']),
            self::event('sale,reversed', ['org' => 'one', 'product' => '2']),
        ]);
        $query = static fn(string $id) => new StreamQuery([
            new StreamQueryBranch(['org' => 'one', 'product' => $id], ['sold', 'sale,reversed']),
        ]);

        $trace->clear();
        $first = $store->load($query('1'));
        static::assertSame([3], $first->sequences);
        static::assertSame([], $store->load($query('1'), from: $first->checkpoint)->sequences);
        [$one, $two] = $store->loadMany([new StreamRead($query('1')), new StreamRead($query('2'))]);
        static::assertSame([3], $one->sequences);
        static::assertSame([5], $two->sequences);
        foreach ($trace->entries() as $entry) {
            static::assertStringNotContainsString('sequence + 0', (string) $entry->sql);
            static::assertStringContainsString('event_type = ANY(', (string) $entry->sql);
            static::assertStringContainsString('ANY(e.domain_ids)', (string) $entry->sql);
            static::assertStringContainsString('domain_ids @>', (string) $entry->sql);
        }

        $trace->clear();
        $scope = StreamQuery::forStream(new DomainIdentifier('org', 'one'));
        static::assertSame([3, 4, 5], $store->load($scope)->sequences);
        static::assertStringNotContainsString('@>', (string) $trace->entries()[0]->sql);
    }

    public function test_query_streams_keeps_the_parameter_count_constant_as_scoped_alternatives_grow(): void
    {
        $trace = new SqlTrace();
        $config = new Configuration();
        $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $store = $this->fixture('query-streams', $config)->store;
        $store->append([
            self::event('sold', ['org' => 'one', 'product' => '2']),
            self::event('sold', ['org' => 'two', 'product' => '512']),
            self::event('sold', ['org' => 'one', 'product' => '512']),
        ]);
        $branches = [];
        for ($i = 1; $i <= 512; ++$i) {
            $branches[] = new StreamQueryBranch(['org' => 'one', 'product' => (string) $i]);
        }

        $trace->clear();
        static::assertSame([1], $store->load(new StreamQuery(array_slice($branches, 0, 2)))->sequences);
        static::assertSame([1, 3], $store->load(new StreamQuery($branches))->sequences);
        [$small, $large] = $trace->entries();
        static::assertCount(count($small->parameters), $large->parameters);
    }

    public function test_query_builders_preserve_the_original_and_normalize_named_type_arguments(): void
    {
        $course = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $student = StreamQuery::forStream(new DomainIdentifier('student', 's1'));
        $query = StreamQuery::anyOf($course, StreamQuery::anyOf($student))->ofTypes(
            created: 'created',
            updated: 'updated',
        );

        static::assertSame([], $course->branches[0]->eventTypes);
        static::assertSame([], $student->branches[0]->eventTypes);
        static::assertCount(2, $query->branches);
        foreach ($query->branches as $branch) {
            static::assertSame(['created', 'updated'], $branch->eventTypes);
        }
        static::assertTrue($query->matches(self::event('created', ['course' => 'c1'])));
        static::assertFalse($query->matches(self::event('deleted', ['student' => 's1'])));
        static::assertFalse($query->matches(self::event('created', ['course' => 'other'])));
        static::assertFalse(StreamQuery::none()->matches(self::event(domainIds: ['course' => 'c1'])));
    }
}
