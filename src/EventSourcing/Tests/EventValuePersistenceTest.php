<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\StatickClock;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class EventValuePersistenceTest extends StorageTestCase
{
    public function test_in_memory_recording_time_is_fixed_at_append_by_the_supplied_clock(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-10-25T02:30:00.123456+02:00'));
        $store = new InMemoryEventStore($clock);
        $event = self::event(domainIds: ['course' => '1']);
        static::assertNull($event->recordedAt);

        $store->append([$event]);
        $clock->sleep(Duration::hours(1));

        $recordedAt = $store->load(StreamQuery::all())->events[0]->recordedAt;
        static::assertSame('2026-10-25T00:30:00.123456Z', (string) $recordedAt);
    }

    #[DataProvider('backends')]
    public function test_batched_events_keep_order_payload_identifiers_and_metadata(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $domainIds = ['course' => 'course-"123"\\example', 'student' => 's1'];
        $query = StreamQuery::forStream(new DomainIdentifier('course', $domainIds['course']));
        $metadata = ['message_id' => 'event-1', 'correlation_id' => 'trace-1', 'tags' => ['a', 'b']];
        $payload = ['name' => 'Événement', 'nested' => ['slot' => 1], 'active' => true, 'optional' => null];
        $store->append([
            self::event('unregistered.created', $domainIds, $payload, $metadata),
            self::event('unregistered.updated', ['course' => $domainIds['course'], 'student' => 's2'], ['slot' => 2]),
        ], $store->load($query)->appendCondition());

        $events = $store->load($query)->events;
        static::assertSame(['unregistered.created', 'unregistered.updated'], array_column($events, 'eventType'));
        static::assertSame(self::sortAssociativeKeys($domainIds), self::sortAssociativeKeys($events[0]->domainIds));
        static::assertSame(self::sortAssociativeKeys($payload), self::sortAssociativeKeys($events[0]->payload));
        static::assertSame(self::sortAssociativeKeys($metadata), self::sortAssociativeKeys($events[0]->metadata));
        static::assertSame([], $events[1]->metadata);
        foreach ($events as $event) {
            static::assertInstanceOf(Instant::class, $event->recordedAt);
        }
        static::assertTrue($events[0]->recordedAt->equals($events[1]->recordedAt));
        static::assertSame(
            [2],
            array_column(
                array_column(
                    $store->load(StreamQuery::forStream(
                        new DomainIdentifier('course', $domainIds['course']),
                        new DomainIdentifier('student', 's2'),
                    ))->events,
                    'payload',
                ),
                'slot',
            ),
        );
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
