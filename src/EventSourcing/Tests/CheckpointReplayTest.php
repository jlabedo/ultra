<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use Doctrine\DBAL\Configuration;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Sequence;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamQueryBranch;
use Ultra\EventStore\StreamRead;
use Ultra\EventStore\Tests\Support\StorageTestCase;
use Ultra\EventStore\TransactionSnapshot;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

/** @internal */
#[CoversNamespace('Ultra\EventStore')]
#[CoversNamespace('Ultra\EventStore_Postgres')]
final class CheckpointReplayTest extends StorageTestCase
{
    #[DataProvider('backends')]
    public function test_the_store_shares_its_default_budget_and_honors_explicit_limits(string $backend): void
    {
        $store = new \Ultra\EventStore\EventStoreUnitOfWork($this->fixture($backend, defaultBatchSize: 2)->store);
        $store->append(array_fill(0, 3, self::event('created', ['course' => 'one'])));
        $store->flush();
        $query = StreamQuery::all();
        $first = $store->load($query);
        static::assertCount(2, $first->events);
        static::assertTrue($first->hasMore);
        static::assertCount(1, $store->load($query, $first->checkpoint)->events);
        static::assertCount(3, $store->load($query, batchSize: 3)->events);
        $reads = [new StreamRead($query), new StreamRead($query)];
        foreach ($store->loadMany($reads) as $page) {
            static::assertCount(1, $page->events);
        }
        foreach ($store->loadMany($reads, batchSize: 2) as $page) {
            static::assertCount(2, $page->events);
        }
    }

    #[DataProvider('backends')]
    public function test_the_store_rejects_a_non_positive_default_batch_size(string $backend): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->fixture($backend, defaultBatchSize: 0);
    }

    #[DataProvider('postgresBackends')]
    public function test_interleaved_appends_resume_late_commits_once_and_preserve_the_original_snapshot(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $reader = $fixture->store;
        $dsn = (string) getenv('ULTRA_TEST_POSTGRES_DSN');
        $a = PostgresConnectionSupport::sharedConnection($dsn, 'early');
        $b = PostgresConnectionSupport::sharedConnection($dsn, 'late');
        $early = PostgresTestSupport::storeForImplementation($a, $fixture->prefix, $backend);
        $late = PostgresTestSupport::storeForImplementation($b, $fixture->prefix, $backend);
        $query = StreamQuery::all()->ofTypes('created', 'updated');
        $manual = StreamQuery::forStream(new DomainIdentifier('task', 'manual'));
        try {
            $a->beginTransaction();
            $early->append([self::event('replanned', ['visit' => '1'])]);
            $b->beginTransaction();
            $late->append([
                self::event('created', ['task' => 'manual', 'tenant' => 'other']),
                self::event('updated', ['task' => 'manual', 'tenant' => 'one']),
            ]);
            $early->append([self::event('created', ['task' => 'auto'])]);
            $a->commit();
            $first = $reader->load($query);
            static::assertSame([4], $first->sequences);
            $saved = Checkpoint::deserialize($first->checkpoint->serialize());
            $reader->append([self::event('updated', ['task' => 'auto', 'tenant' => 'other'])]);
            $second = $reader->load($query, $saved);
            static::assertSame([5], $second->sequences);
            $guard = $reader
                ->load(StreamQuery::anyOf($manual, StreamQuery::forStream(new DomainIdentifier('task', 'auto'))))
                ->appendCondition();
            $b->commit();
            $bound = $reader->load($query)->checkpoint;
            $bounded = $reader->load($query, $saved, $bound, 2);
            static::assertSame([2, 3], $bounded->sequences);
            static::assertTrue($bounded->hasMore);
            static::assertSame([5], $reader->load($query, $bounded->checkpoint, $bound)->sequences);
            static::assertSame([4], $reader->load($query, to: $saved)->sequences);
            static::assertSame([4, 5], $reader->load($query, to: $second->checkpoint)->sequences);
            $read = new StreamRead($manual, $second->checkpoint);
            $filtered = new StreamRead($manual->ofTypes('updated'), $second->checkpoint);
            $otherTask = StreamQuery::forStream(new DomainIdentifier('task', 'auto'))->ofTypes('updated');
            $pages = $reader->loadMany([
                $filtered,
                new StreamRead($otherTask, $saved),
                new StreamRead($filtered->query, $bound),
            ]);
            static::assertSame([3], $pages[0]->sequences);
            static::assertSame([5], $pages[1]->sequences);
            static::assertSame([], $pages[2]->sequences);
            $scoped = static fn(string $task): StreamQuery => StreamQuery::forStream(
                new DomainIdentifier('task', $task),
                new DomainIdentifier('tenant', 'one'),
            );
            $scopedPages = $reader->loadMany([
                new StreamRead($scoped('manual'), $saved),
                new StreamRead($scoped('auto'), $saved),
                new StreamRead($scoped('manual'), $bound),
            ], batchSize: 1);
            static::assertSame([[3], [], []], array_column($scopedPages, 'sequences'));
            static::assertFalse($scopedPages[0]->hasMore);
            foreach ([$read, new StreamRead($query, $saved)] as $other) {
                static::assertSame([2, 3], $reader->loadMany([$read, $other])[0]->sequences);
            }
            $page = $reader->load($query, $second->checkpoint, batchSize: 1);
            static::assertSame([2], $page->sequences);
            static::assertTrue($page->hasMore);
            static::assertSame([2, 4, 5], $reader->load($query, to: $page->checkpoint)->sequences);
            $cursor = Checkpoint::deserialize($page->checkpoint->serialize());
            $combined = $cursor->merge($second->checkpoint);
            static::assertSame([3], $reader->loadMany([new StreamRead($manual, $combined), $read])[0]->sequences);
            $last = $reader->load($query, $cursor);
            static::assertSame([3], $last->sequences);
            static::assertCount(1, $last->checkpoint->snapshots);
            static::assertTrue($last->checkpoint->covers($second->checkpoint));
            static::assertFalse($second->checkpoint->covers($last->checkpoint));
            static::assertSame([], $reader->load($query, $last->checkpoint)->sequences);
            $this->expectException(\Ultra\EventStore\Exception\ConcurrencyException::class);
            $reader->append([self::event('other', ['task' => 'guarded'])], $guard);
        } finally {
            PostgresConnectionSupport::resetSharedConnection($a);
            PostgresConnectionSupport::resetSharedConnection($b);
        }
    }

    public function test_positions_and_transactional_prefixes_round_trip_and_compact_together(): void
    {
        $start = Checkpoint::beginning();
        static::assertSame('{"snapshots":[]}', $start->serialize());
        static::assertEquals($start, Checkpoint::at(Sequence::beginning()));
        $position = Checkpoint::at(new Sequence(2));
        static::assertSame('{"snapshots":[{"through":2}]}', $position->serialize());
        $snapshot = new Checkpoint(new TransactionSnapshot(5, 10, [7], 11));
        $merged = $snapshot->merge($position);
        $restored = Checkpoint::deserialize($merged->serialize());
        static::assertEquals($merged, $restored);
        static::assertTrue($restored->contains(new Sequence(2)));
        static::assertTrue($restored->contains(new Sequence(2), 7));
        static::assertFalse($restored->contains(new Sequence(3), 7));
        static::assertTrue($restored->contains(new Sequence(4), 9));
        static::assertFalse($restored->contains(new Sequence(4), 10));
        static::assertTrue($restored->contains(new Sequence(5), 11));
        static::assertFalse($restored->contains(new Sequence(6), 9));
        static::assertTrue($restored->covers($position));
        static::assertFalse($snapshot->covers($position));
        static::assertEquals($position, $restored->through(2));
        $advanced = Checkpoint::at(new Sequence(5));
        static::assertEquals($advanced, $restored->merge($advanced));
        static::assertEquals($advanced, $advanced->merge($restored));
    }

    #[DataProvider('invalidCursors')]
    public function test_invalid_persisted_cursors_are_rejected_with_a_domain_input_error(string $serialized): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Checkpoint::deserialize($serialized);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCursors(): iterable
    {
        yield 'invalid transaction' => [
            '{"snapshots":[{"through":3,"xmax":5,"inProgress":[5],"own":null}]}',
        ];
        yield 'legacy checkpoint' => ['{"gapFloor":3,"gapSeqNos":[]}'];
        yield 'mixed formats' => ['{"snapshots":[],"gapFloor":2}'];
        yield 'missing visibility' => ['{"snapshots":[{"through":3,"xmax":5}]}'];
        yield 'non-integer position' => ['{"snapshots":[{"through":"2"}]}'];
        yield 'non-array snapshots' => ['{"snapshots":{}}'];
        yield 'negative position' => ['{"snapshots":[{"through":-1}]}'];
    }

    #[DataProvider('backends')]
    public function test_many_reads_match_independent_pages_for_overlapping_queries_and_positions(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $store->append([
            self::event('created', ['course' => '1']),
            self::event('created', ['course' => '01']),
            self::event('renamed', ['course' => '1']),
            self::event('created', ['course' => '1']),
            self::event('created', ['course' => '1']),
        ]);
        $start = $store->load(StreamQuery::all(), batchSize: 1)->sequences[0];
        $one = StreamQuery::forStream(new DomainIdentifier('course', '1'))->ofTypes('created');
        $other = StreamQuery::forStream(new DomainIdentifier('course', '01'))->ofTypes('created');
        $reads = [
            '01' => new StreamRead($other, Checkpoint::at(new Sequence($start))),
            17 => new StreamRead($one, Checkpoint::beginning()),
            'same' => new StreamRead($one, Checkpoint::at(new Sequence($start + 3))),
            'empty' => new StreamRead($other, Checkpoint::at(new Sequence($start + 1000))),
        ];
        static::assertSame([], $store->loadMany([]));
        foreach ([
            $reads,
            $reads
                + [
                    'all' => new StreamRead(StreamQuery::all()),
                    'none' => new StreamRead(StreamQuery::none(), Checkpoint::at(new Sequence($start + 2))),
                    'combined' => new StreamRead(StreamQuery::anyOf($one, $other)),
                ],
        ] as $batch) {
            $pages = $store->loadMany($batch, batchSize: 1);
            static::assertSame(array_keys($batch), array_keys($pages));
            foreach ($batch as $key => $read) {
                $single = $store->load($read->query, $read->from, batchSize: 1);
                $page = $pages[$key];
                static::assertEquals($single->baseQuery, $page->baseQuery);
                static::assertEquals($single->events, $page->events);
                static::assertSame($single->sequences, $page->sequences);
                static::assertSame($single->transactionIds, $page->transactionIds);
                static::assertSame($single->hasMore, $page->hasMore);
                // Unrelated commits can advance xmax between the two statements.
                static::assertSame(
                    $store->load($read->query, $single->checkpoint)->sequences,
                    $store->load($read->query, $page->checkpoint)->sequences,
                );
            }
            static::assertTrue($pages[17]->hasMore);
            static::assertSame([$start], $pages[17]->sequences);
            static::assertSame(
                [$start + 3, $start + 4],
                $store->loadMany([
                    'next' => new StreamRead($one, $pages[17]->checkpoint),
                ])['next']->sequences,
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $store->loadMany([], batchSize: 0);
    }

    #[DataProvider('postgresBackends')]
    public function test_distant_cursors_and_more_than_32_identifiers_share_one_statement(string $backend): void
    {
        $trace = new SqlTrace();
        $config = new Configuration();
        $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $store = $this->fixture($backend, $config)->store;
        $reads = [];
        $events = [];
        for ($i = 1; $i <= 64; ++$i) {
            $events[] = self::event('created', ['course' => (string) $i]);
            $reads[] = new StreamRead(
                StreamQuery::forStream(new DomainIdentifier('course', (string) $i)),
                Checkpoint::at(new Sequence($i - 1)),
            );
        }
        for ($i = 0; $i < 15; ++$i) {
            $events[] = self::event('created', ['course' => '1']);
        }
        $store->append($events);
        $trace->clear();
        $pages = $store->loadMany($reads);
        static::assertCount(1, $trace->entries());
        static::assertSame([1, ...range(65, 78)], $pages[0]->sequences);
        static::assertTrue($pages[0]->hasMore);
        foreach (array_slice($pages, 1, null, true) as $key => $page) {
            static::assertSame([$key + 1], $page->sequences);
            static::assertFalse($page->hasMore);
        }
    }

    #[Group('slow')]
    public function test_scoped_reads_can_split_when_repeating_the_type_filter_exceeds_the_bind_limit(): void
    {
        $store = $this->fixture('query-streams')->store;
        $store->append([
            self::event('created', ['org' => 'one', 'product' => 'a']),
            self::event('created', ['org' => 'two', 'product' => 'b']),
        ]);
        // Each separate read fits. The shared statement binds the types for both late commits and the tail.
        $types = ['created', ...array_map(strval(...), range(1, 32_761))];
        $reads = [];
        foreach (['a', 'b'] as $product) {
            $branch = new StreamQueryBranch(['org' => 'one', 'product' => $product], $types);
            $reads[] = new StreamRead(new StreamQuery([$branch]));
        }

        static::assertSame([[1], []], array_column($store->loadMany($reads), 'sequences'));
    }

    public function test_query_streams_shares_one_snapshot_for_more_than_256_scoped_reads(): void
    {
        $trace = new SqlTrace();
        $config = new Configuration();
        $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $store = $this->fixture('query-streams', $config)->store;
        $store->append([
            self::event('created', ['org' => '01', 'product' => '0', 'region' => 'eu']),
            self::event('created', ['org' => '1', 'product' => '0', 'region' => 'us']),
            self::event('renamed', ['org' => '1', 'product' => '0', 'region' => 'eu']),
            self::event('created', ['org' => '1', 'product' => '0', 'region' => 'eu']),
            self::event('created', ['org' => '1', 'product' => '0', 'region' => 'eu']),
            self::event('created', ['org' => '1', 'product' => '256', 'region' => 'eu']),
        ]);
        $reads = [];
        for ($i = 0; $i <= 256; ++$i) {
            $reads['product-' . $i] = new StreamRead(StreamQuery::forStream(
                new DomainIdentifier('org', '1'),
                new DomainIdentifier('region', 'eu'),
                new DomainIdentifier('product', (string) $i),
            )->ofTypes('created'));
        }

        $trace->clear();
        $pages = $store->loadMany($reads, batchSize: 1);
        static::assertCount(1, $trace->entries());
        static::assertSame(array_keys($reads), array_keys($pages));
        static::assertSame([4], $pages['product-0']->sequences);
        static::assertTrue($pages['product-0']->hasMore);
        static::assertSame([], $pages['product-1']->sequences);
        static::assertSame([6], $pages['product-256']->sequences);
        static::assertFalse($pages['product-256']->hasMore);
    }

    #[DataProvider('postgresBackends')]
    public function test_distant_filtered_reads_keep_their_keys_and_page_limits_in_one_statement(string $backend): void
    {
        $trace = new SqlTrace();
        $config = new Configuration();
        $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $fixture = $this->fixture($backend, $config);
        $store = $fixture->store;
        $query = StreamQuery::forStream(new DomainIdentifier('course', '1'))->ofTypes('created');
        $event = self::event('created', ['course' => '1']);
        $store->append([$event]);
        $old = $store->load($query)->checkpoint;
        $fixture->connection?->executeStatement(
            "ALTER TABLE {$fixture->prefix}events ALTER COLUMN sequence RESTART WITH 100000",
        );
        $store->append([$event]);
        $recent = $store->load($query)->checkpoint;
        $store->append([self::event('updated', ['course' => '1']), $event]);

        $trace->clear();
        $pages = $store->loadMany([
            'recent' => new StreamRead($query, $recent),
            'old' => new StreamRead($query, $old),
            'empty' => new StreamRead(
                StreamQuery::forStream(new DomainIdentifier('course', '2'))->ofTypes('created'),
                $recent,
            ),
        ], batchSize: 1);

        static::assertCount(1, $trace->entries());
        static::assertSame(['recent', 'old', 'empty'], array_keys($pages));
        static::assertSame([100_002], $pages['recent']->sequences);
        static::assertFalse($pages['recent']->hasMore);
        static::assertSame([100_000], $pages['old']->sequences);
        static::assertTrue($pages['old']->hasMore);
        static::assertSame([], $pages['empty']->sequences);
        static::assertEquals($recent, $pages['empty']->checkpoint);
        static::assertSame([100_002], $store->load($query, $pages['old']->checkpoint)->sequences);
    }

    #[DataProvider('backends')]
    public function test_a_page_size_must_be_positive_even_for_an_empty_query(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $this->expectException(\InvalidArgumentException::class);
        $store->load(StreamQuery::none(), batchSize: 0);
    }

    #[DataProvider('replayQueries')]
    public function test_catch_up_and_bounded_replay_paginate_without_repeating_or_leaking_events(
        string $backend,
        bool $byType,
    ): void {
        $store = $this->fixture($backend)->store;
        $query = $byType
            ? StreamQuery::all()->ofTypes('created', 'renamed', 'archived', 'restored')
            : StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $empty = $store->load($query)->checkpoint;
        $store->append([
            self::event('created', ['course' => 'c1'], ['name' => 'first']),
            self::event($byType ? 'unrelated' : 'renamed', ['course' => 'other'], ['name' => 'other']),
            self::event('renamed', ['course' => 'c1'], ['name' => 'second']),
            self::event('archived', ['course' => 'c1'], ['name' => 'third']),
            self::event('renamed', ['course' => 'c1'], ['name' => 'fourth']),
            self::event($byType ? 'unrelated' : 'created', ['course' => 'other'], ['name' => 'outside bound stream']),
        ]);
        $history = $store->load(StreamQuery::all());
        $start = $history->sequences[0];
        $saved = $history->checkpoint;
        $store->append([self::event('restored', ['course' => 'c1'], ['name' => 'later'])]);

        $first = $store->load($query, batchSize: 2);
        $second = $store->load($query, from: $first->checkpoint, batchSize: 2);
        static::assertSame(['first', 'second'], array_column(array_column($first->events, 'payload'), 'name'));
        static::assertSame(['third', 'fourth'], array_column(array_column($second->events, 'payload'), 'name'));
        static::assertSame([$start, $start + 2], $first->sequences);
        static::assertSame([$start + 3, $start + 4], $second->sequences);
        static::assertTrue($first->hasMore);
        static::assertTrue($second->hasMore);
        static::assertFalse($first->checkpoint->contains(new Sequence($start + 3)));
        $last = $store->load($query, from: $second->checkpoint, batchSize: 2);
        static::assertSame(['later'], array_column(array_column($last->events, 'payload'), 'name'));
        static::assertSame([$start + 6], $last->sequences);
        static::assertFalse($last->hasMore);
        if ('memory' === $backend) {
            static::assertEquals(Checkpoint::at(new Sequence($start + 6)), $last->checkpoint);
        }
        $caughtUp = $store->load($query, from: $last->checkpoint);
        static::assertSame([], $caughtUp->events);
        static::assertSame([], $caughtUp->sequences);
        static::assertFalse($caughtUp->hasMore);
        static::assertEquals($last->checkpoint, $caughtUp->checkpoint);
        $complete = $store->load($query, batchSize: 5);
        static::assertCount(5, $complete->events);
        static::assertFalse($complete->hasMore);

        $replayFirst = $store->load($query, to: $saved, batchSize: 2);
        $replayLast = $store->load($query, from: $replayFirst->checkpoint, to: $saved, batchSize: 2);
        static::assertSame(['first', 'second'], array_column(array_column($replayFirst->events, 'payload'), 'name'));
        static::assertTrue($replayFirst->hasMore);
        static::assertTrue($replayFirst->checkpoint->contains(
            new Sequence($start + 2),
            $replayFirst->transactionIds[1] ?? null,
        ));
        static::assertFalse($replayFirst->checkpoint->contains(new Sequence($start + 3)));
        static::assertSame(['third', 'fourth'], array_column(array_column($replayLast->events, 'payload'), 'name'));
        static::assertSame($first->sequences, $replayFirst->sequences);
        static::assertSame($second->sequences, $replayLast->sequences);
        static::assertFalse($replayLast->hasMore);
        static::assertEquals($saved, $replayLast->checkpoint);
        static::assertSame([], $store->load($query, to: $empty)->events);
        static::assertEquals($empty, $store->load($query, to: $empty)->checkpoint);
        static::assertEquals($saved, $store->load(StreamQuery::none(), from: $empty, to: $saved)->checkpoint);
        static::assertEquals($saved, $store->load(StreamQuery::none(), from: $saved)->checkpoint);
        static::assertFalse($store->load($query, to: $empty)->hasMore);
        static::assertFalse($store->load(StreamQuery::none(), from: $empty, to: $saved)->hasMore);
        static::assertFalse($store->load(StreamQuery::none(), from: $saved)->hasMore);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function replayQueries(): iterable
    {
        foreach (self::backends() as $backend => [$implementation]) {
            yield $backend . ' exact stream' => [$implementation, false];
            yield $backend . ' event types' => [$implementation, true];
        }
    }

    #[DataProvider('backends')]
    public function test_explicit_positions_split_replay_and_catch_up_at_the_same_boundary(string $backend): void
    {
        $store = $this->fixture($backend)->store;
        $query = StreamQuery::forStream(new DomainIdentifier('course', 'c1'));
        $store->append([
            self::event('created', ['course' => 'c1']),
            self::event('updated', ['course' => 'c1']),
            self::event('archived', ['course' => 'c1']),
        ]);
        [$first, $second, $third] = $store->load($query)->sequences;
        $checkpoint = Checkpoint::deserialize(Checkpoint::at(new Sequence($second))->serialize());
        static::assertSame([$third], $store->load($query, from: $checkpoint)->sequences);
        static::assertSame([$first, $second], $store->load($query, to: $checkpoint)->sequences);
        $caughtUp = $store->load($query, $checkpoint)->checkpoint;
        static::assertSame([], $store->load($query, $caughtUp)->sequences);
        static::assertSame([$first, $second, $third], $store->load($query, to: $caughtUp)->sequences);
    }

    public function test_a_position_between_in_memory_events_splits_replay_from_catch_up(): void
    {
        $store = $this->store();
        $other = $this->store();
        $query = StreamQuery::all();
        $first = self::event('created', ['course' => 'c1']);
        $last = self::event('archived', ['course' => 'c1']);
        $store->append([$first]);
        $other->append([self::event('created', ['course' => 'c2'])]);
        $between = $other->load($query)->checkpoint;
        $store->append([$last]);

        $replay = $store->load($query, to: $between, batchSize: 1);
        static::assertSame([$first], $replay->events);
        static::assertFalse($replay->hasMore);
        static::assertSame($between, $replay->checkpoint);
        static::assertSame([$last], $store->load($query, from: $between)->events);
    }
}
