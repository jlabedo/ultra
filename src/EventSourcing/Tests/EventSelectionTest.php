<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamQueryBranch;
use Ultra\EventStore\Tests\Support\MutableDomainId;
use Ultra\EventStore\Tests\Support\StorageTestCase;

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
