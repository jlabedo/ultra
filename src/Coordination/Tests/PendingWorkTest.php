<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Coordination\Tests\Support\CoordinationTestCase;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\Coordination_Postgres\Tracking\PostgresDirtyKeyTracker;

/** @internal */
#[CoversNamespace('Ultra\Coordination')]
#[CoversNamespace('Ultra\Coordination_Postgres')]
final class PendingWorkTest extends CoordinationTestCase
{
    #[DataProvider('backends')]
    public function test_observations_coalesce_pairs_prioritize_busy_keys_and_limit_each_channel(string $backend): void
    {
        $tracker = $this->tracker($backend);
        static::assertSame([], $tracker->pending());
        static::assertSame([], $tracker->pendingForChannel('absent'));
        foreach ([['b', 'z'], ['a', 'z'], ['a', 'a'], ['a', 'busy'], ['a', 'busy']] as [$channel, $key]) {
            $tracker->bump($channel, $key);
        }
        $expected = [
            new PendingKey('a', 'busy', 2),
            new PendingKey('a', 'a', 1),
            new PendingKey('a', 'z', 1),
            new PendingKey('b', 'z', 1),
        ];
        static::assertEquals($expected, $tracker->pending());
        static::assertEquals(array_slice($expected, 0, 2), $tracker->pending(2));
        static::assertEquals(array_slice($expected, 0, 3), $tracker->pendingForChannel('a'));
        static::assertEquals([$expected[0]], $tracker->pendingForChannel('a', 1));
        static::assertSame([], $tracker->pending(0));
        static::assertSame([], $tracker->pendingForChannel('a', 0));
        for ($key = 0; $key < 257; ++$key) {
            $tracker->bump('many', (string) $key);
        }
        static::assertCount(256, $tracker->pending());
        static::assertCount(256, $tracker->pendingForChannel('many'));
    }

    #[DataProvider('backends')]
    public function test_numeric_channel_names_preserve_their_string_identity(string $backend): void
    {
        $tracker = $this->tracker($backend);
        $tracker->bump('42', 'key');

        static::assertEquals([new PendingKey('42', 'key', 1)], $tracker->pending());
        static::assertEquals([new PendingKey('42', 'key', 1)], $tracker->pendingForChannel('42'));
        static::assertSame(['42'], $tracker->pendingChannels());
    }

    #[DataProvider('backends')]
    public function test_pending_channel_pages_are_distinct_bounded_and_exclude_drained_channels(string $backend): void
    {
        $tracker = $this->tracker($backend);
        $tracker->bump('c', 'key');
        $tracker->bump('a', 'first');
        $tracker->bump('a', 'second');
        $tracker->bump('b', 'key');
        $tracker->drainSeen('b', ['key' => 1]);

        static::assertSame(['a'], $tracker->pendingChannels(limit: 1));
        static::assertSame(['c'], $tracker->pendingChannels(after: 'a', limit: 1));
        static::assertSame(['a', 'c'], $tracker->pendingChannels());
        static::assertSame([], $tracker->pendingChannels(after: 'c'));
        static::assertSame([], $tracker->pendingChannels(limit: 0));
    }

    #[DataProvider('backends')]
    public function test_batched_bumps_increment_each_distinct_pair_once_per_call(string $backend): void
    {
        $tracker = $this->tracker($backend);
        $special = "clé,avec'quote\"et\\slash";
        $tracker->bump('42', '7');
        $seen = $tracker->pendingForChannel('42')[0];

        $pairs = [
            ['channel' => '42', 'key' => '7'],
            ['channel' => '42', 'key' => $special],
            ['channel' => '042', 'key' => '7'],
            ['channel' => '42', 'key' => '7'],
            ['channel' => '42', 'key' => $special],
            ['channel' => '42', 'key' => '7'],
        ];
        $tracker->bumpMany($pairs);
        $tracker->bumpMany([]);

        static::assertEquals(
            [
                new PendingKey('42', '7', 2),
                new PendingKey('42', $special, 1),
            ],
            $tracker->pendingForChannel('42'),
        );
        static::assertEquals([new PendingKey('042', '7', 1)], $tracker->pendingForChannel('042'));

        $tracker->bumpMany($pairs);
        static::assertSame(1, $tracker->drainSeen($seen->channel, [$seen->key => $seen->counter]));
        static::assertEqualsCanonicalizing(
            [
                new PendingKey('42', '7', 2),
                new PendingKey('42', $special, 2),
            ],
            $tracker->pendingForChannel('42'),
        );
        static::assertEquals([new PendingKey('042', '7', 2)], $tracker->pendingForChannel('042'));
    }

    public function test_postgres_batched_bumps_roll_back_with_the_caller_transaction(): void
    {
        [$connection, $table] = $this->postgresTable('dirty_keys');
        $tracker = new PostgresDirtyKeyTracker($connection, $table);
        $tracker->bump('orders', 'existing');

        $connection->beginTransaction();
        try {
            $tracker->bumpMany([
                ['channel' => 'orders', 'key' => 'existing'],
                ['channel' => 'audit', 'key' => 'new'],
            ]);
            static::assertEquals(
                [
                    new PendingKey('orders', 'existing', 2),
                    new PendingKey('audit', 'new', 1),
                ],
                $tracker->pending(),
            );
        } finally {
            $connection->rollBack();
        }

        static::assertEquals([new PendingKey('orders', 'existing', 1)], $tracker->pending());
    }

    #[DataProvider('backends')]
    public function test_acknowledgement_subtracts_only_observed_work_and_preserves_other_channels(string $backend): void
    {
        $tracker = $this->tracker($backend);
        $key = "id,with'quote\"and\\slash";
        foreach ([['a', '42'], ['a', $key], ['a', $key], ['b', $key]] as [$channel, $id]) {
            $tracker->bump($channel, $id);
        }
        $seen = ['missing' => 3, $key => $tracker->pendingForChannel('a')[0]->counter, '42' => 1];
        $tracker->bump('a', $key);
        static::assertSame(2, $tracker->drainSeen('a', $seen));
        static::assertEquals([new PendingKey('a', $key, 1)], $tracker->pendingForChannel('a'));
        static::assertEquals([new PendingKey('b', $key, 1)], $tracker->pendingForChannel('b'));
        static::assertSame(0, $tracker->drainSeen('a', []));
        static::assertSame(0, $tracker->drainSeen('a', [$key => 0, 'missing' => 3, '42' => -1]));
        static::assertEquals([new PendingKey('a', $key, 1)], $tracker->pendingForChannel('a'));
        static::assertSame(1, $tracker->drainSeen('a', [$key => 10]));
        static::assertSame([], $tracker->pendingForChannel('a'));
        static::assertSame(0, $tracker->drainSeen('a', $seen));
        static::assertSame(0, $tracker->drainSeen('a', [$key => 10]));
        $tracker->bump('a', $key);
        static::assertEquals([new PendingKey('a', $key, 1)], $tracker->pendingForChannel('a'));
    }
}
