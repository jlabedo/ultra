<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\Postgres\PostgresException;
use Ultra\Time\Instant;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class EventValuePersistenceTest extends StorageTestCase
{
    #[DataProvider('backends')]
    public function test_batched_events_keep_order_payload_identifiers_and_metadata(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $domainIds = ['course' => 'course-"123"\\example', 'student' => 's1'];
        $query = StreamQuery::forStream(new DomainIdentifier('course', $domainIds['course']));
        $metadata = [
            'message_id' => '7290bb55-6301-4320-bd5a-132ccb31a80c',
            'correlation_id' => 'dc4a2010-f78d-40de-a9de-e6caae48e023',
            'causation_id' => 'c1332aa4-f689-4de5-8e15-32e74154388d',
            'tags' => ['a', 'b'],
        ];
        $payload = ['name' => 'Événement', 'nested' => ['slot' => 1], 'active' => true, 'optional' => null];
        $updated = new Event(
            'unregistered.updated',
            ['slot' => 2],
            ['course' => $domainIds['course'], 'student' => 's2'],
        );
        $occurredAt = Instant::parse('2001-02-03T04:05:06.123456+05:30');
        $store->append([
            new Event('unregistered.created', $payload, $domainIds, occurredAt: $occurredAt, metadata: $metadata),
            $updated,
        ], $store->load($query)->await()->appendCondition());

        $page = $store->load($query)->await();
        $events = $page->events;
        static::assertSame(
            $events[0]->metadata,
            $store->load($query, to: $page->checkpoint)->await()->events[0]->metadata,
        );
        static::assertSame(['unregistered.created', 'unregistered.updated'], array_column($events, 'eventType'));
        static::assertSame(self::sortAssociativeKeys($domainIds), self::sortAssociativeKeys($events[0]->domainIds));
        static::assertSame(self::sortAssociativeKeys($payload), self::sortAssociativeKeys($events[0]->payload));
        static::assertSame(self::sortAssociativeKeys($metadata), self::sortAssociativeKeys($events[0]->metadata));
        static::assertSame([], $events[1]->metadata);
        foreach ([$events, $store->load($query, to: $page->checkpoint)->await()->events] as $replay) {
            static::assertEquals($occurredAt, $replay[0]->occurredAt);
            static::assertEquals($updated->occurredAt, $replay[1]->occurredAt);
        }
        static::assertSame(
            [2],
            array_column(
                array_column(
                    $store
                        ->load(StreamQuery::forStream(
                            new DomainIdentifier('course', $domainIds['course']),
                            new DomainIdentifier('student', 's2'),
                        ))
                        ->await()->events,
                    'payload',
                ),
                'slot',
            ),
        );
    }

    #[DataProvider('postgresBackends')]
    public function test_invalid_uuid_rejects_the_batch(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        try {
            $store->append([
                self::event('created', ['course' => 'c1']),
                self::event('renamed', ['course' => 'c1'], metadata: ['message_id' => 'invalid']),
            ]);
            static::fail('PostgreSQL must reject an invalid message UUID.');
        } catch (PostgresException $error) {
            static::assertSame('22P02', $error->sqlState);
        }

        static::assertSame([], $store->load(StreamQuery::all())->await()->events);
    }

    /**
     * Ignore associative-key order from JSONB without changing list order or scalar types.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function sortAssociativeKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            $values[$key] = self::sortAssociativeKeys($value);
        }
        if (!array_is_list($values)) {
            ksort($values);
        }

        return $values;
    }
}
