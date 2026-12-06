<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\SignedRefreshWork;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Testing\PostgresConnectionSupport;

final class PostgresCacheRefreshTest extends TestCase
{
    private Connection $db;
    private Connection $peer;
    private string $schema;
    private DailyCounts $counts;
    private PostgresCacheRefresh $cache;
    private PostgresCacheRefresh $producer;
    private PostgresAsyncQueue $queue;
    private QueueWorker $consumer;
    private RefreshWorker $worker;

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN for the cache refresh guarantees.');
        }
        $this->db = PostgresConnectionSupport::connection($dsn);
        $this->peer = PostgresConnectionSupport::connection($dsn);
        $this->schema = 'refresh_test_' . bin2hex(random_bytes(6));
        $this->db->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach ([$this->db, $this->peer] as $db) {
            $db->executeStatement('SET search_path TO ' . $this->schema);
            $db->executeStatement("SET lock_timeout = '500ms'");
        }
        $statements = new PostgresCacheRefreshSchema()->createStatements();
        foreach ($statements as $statement) {
            $this->db->executeStatement($statement);
        }
        foreach (new PostgresAsyncQueueSchema()->createStatements() as $sql) {
            $this->db->executeStatement($sql);
        }
        $this->db->executeStatement('CREATE TABLE action (username text, day date)');
        $this->db->executeStatement(
            'CREATE TABLE daily_total (username text, day date, total bigint, PRIMARY KEY (username, day))',
        );
        $codec = new MapperAsyncEnvelopeCodec(new UltraNormalizer());
        $this->queue = new PostgresAsyncQueue($this->db, $codec);
        $this->cache = new PostgresCacheRefresh($this->db, $this->queue);
        $this->producer = new PostgresCacheRefresh($this->peer, new PostgresAsyncQueue($this->peer, $codec));
        $this->counts = new DailyCounts($this->db);
        $this->worker = $this->cache->worker(['counts' => $this->counts], maxPagesPerWake: 1);
        $container = new Container();
        $container->set(RefreshWorker::class, $this->worker);
        $this->consumer = new QueueWorker($this->queue, $container);
    }

    protected function tearDown(): void
    {
        if (isset($this->db, $this->schema)) {
            $this->peer->close();
            while ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $this->db->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->db->close();
        }
    }

    public function test_offline_deployment_resumes_committed_pages_and_activates_pending_tags(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->activate('other', 'unrelated', 'key');
        $this->counts->afterRead = function (): void {
            $this->counts->afterRead = static fn() => throw new \RuntimeException('interrupted');
        };
        try {
            $this->cache->backfill('counts', $this->worker);
            self::fail('The failed page must interrupt backfill.');
        } catch (\RuntimeException $error) {
            self::assertSame('interrupted', $error->getMessage());
        }
        self::assertSame(['Alice'], $this->peer->fetchFirstColumn('SELECT username FROM daily_total'));
        $this->counts->afterRead = null;
        $this->cache->backfill('counts', $this->worker);
        self::assertSame(
            ['Alice', 'Bob'],
            $this->db->fetchFirstColumn('SELECT username FROM daily_total ORDER BY username'),
        );
        $this->peer->beginTransaction();
        $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $this->producer->invalidate([$this->alice()]);
        $this->producer->wake(['daily']);
        try {
            $this->cache->activateFamily('counts');
            self::fail('Activation must wait for the source transaction.');
        } catch (DriverException $error) {
            self::assertSame('55P03', $error->getSQLState());
        }
        $this->peer->commit();
        self::assertSame(['other'], $this->db->fetchFirstColumn('SELECT work FROM cache_refresh_wake'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM async_queue_messages'));
        $this->cache->activateFamily('counts');
        $this->cache->activateFamily('counts');
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM async_queue_messages'));
        $unrelated = $this->queue->reserve();
        self::assertNotNull($unrelated);
        self::assertSame('other', $unrelated->envelope->message->work);
        $this->consumer->drain();
        self::assertSame(2, $this->aliceCount());
    }

    public function test_new_and_replacement_works_inherit_offline_delivery_until_activation(): void
    {
        $this->cache->backfill('counts', $this->worker);
        $this->cache->activate('second', 'counts', 'another');
        $this->db->transactional(function (): void {
            $this->cache->lockRouting(['counts'], true);
            $this->cache->replace('counts', ['daily'], static fn(): array => ['left' => null, 'right' => null]);
        });
        $this->cache->backfill('counts', $this->worker);
        self::assertNull($this->queue->reserve());
        $this->cache->activateFamily('counts');
        self::assertSame(3, $this->consumer->drain());
    }

    public function test_targeted_refresh_interleaves_with_initial_fill_without_moving_its_binary_cursor(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->activate('daily', 'counts', 'all');
        $this->counts->afterRead = function (): void {
            $this->counts->afterRead = null;
            $this->peer->transactional(function (): void {
                self::assertSame(
                    [[
                        'id' => 'daily',
                        'family' => 'counts',
                        'work_key' => 'all',
                        'phase' => 'building',
                        'signature' => null,
                    ]],
                    $this->producer->works('counts'),
                );
                $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
                $this->producer->invalidate([$this->alice(), $this->alice()]);
                self::assertSame(1, (int) $this->peer->fetchOne('SELECT count(*) FROM cache_refresh_wake'));
            });
        };
        self::assertTrue($this->consumer->processOne());
        $cursor = $this->cursor();
        self::assertSame(bin2hex("Alice\0002026-12-03"), $cursor);
        self::assertSame(1, $this->aliceCount());
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->consumer->processOne());
        self::assertSame(2, $this->aliceCount());
        self::assertSame($cursor, $this->cursor());
        self::assertSame(2, $this->consumer->drain());
        self::assertNull($this->cursor());
        self::assertSame(1, (int) $this->db->fetchOne("SELECT total FROM daily_total WHERE username = 'Bob'"));
    }

    public function test_cutover_drains_an_interrupted_scan_and_tags_then_dispatches_in_the_source_transaction(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->consumer->processOne());
        $changes = ['all' => ['id' => 'daily', 'signature' => null, 'tags' => [$this->alice()['tag']]]];
        $updates = new \Ultra\CacheRefresh\SourceChange($this->cache);
        $append = function () use ($updates, $changes): void {
            $this->db->transactional(fn() => $updates->apply(
                'counts',
                $changes,
                fn() => $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')"),
                fn() => $this->counts->refreshTags('all', [$this->alice()['tag']]),
            ));
        };
        $append();
        self::assertSame(1, $this->aliceCount());
        $this->cache->goLive('daily', $this->counts);
        self::assertSame(2, $this->aliceCount());
        self::assertSame('live', $this->db->fetchOne('SELECT phase FROM cache_refresh_work'));
        $this->db->beginTransaction();
        $append();
        self::assertSame(3, $this->aliceCount());
        $this->db->rollBack();
        self::assertSame(2, $this->aliceCount());
        $append();
        $this->consumer->drain();
        self::assertSame(3, $this->aliceCount());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        $this->expectException(\LogicException::class);
        $this->cache->invalidate([$this->alice()]);
    }

    public function test_cutover_honors_a_new_whole_signal_behind_a_manually_advanced_cursor(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Bob','2026-12-04')");
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->cache->refreshPage('daily', $this->counts));
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $this->cache->invalidate([['work' => 'daily']], wake: false);
        $this->cache->goLive('daily', $this->counts);
        self::assertSame(1, $this->aliceCount());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    public function test_async_routing_reads_family_keys_without_waiting_for_a_work_row_lock(): void
    {
        $this->cache->activate('north', 'accounts', 'region/north');
        $this->cache->activate('south', 'accounts', 'region/south');
        $this->cache->activate('other', 'counts', 'daily');
        $this->peer->beginTransaction();
        try {
            $this->peer->fetchOne("SELECT id FROM cache_refresh_work WHERE id = 'north' FOR UPDATE");
            $routes = $this->db->transactional(fn(): array => $this->cache->routingWorks('accounts'));
            self::assertSame(
                ['north' => 'region/north', 'south' => 'region/south'],
                array_column($routes, 'work_key', 'id'),
            );
        } finally {
            $this->peer->rollBack();
        }
    }

    public function test_batched_silent_and_untagged_invalidations_commit_with_the_producer(): void
    {
        foreach (['a', 'b'] as $work) {
            $this->cache->activate($work, 'counts', $work);
        }
        self::assertSame(2, $this->consumer->drain());
        $this->peer->beginTransaction();
        $targets = [['work' => 'a'], ['work' => 'b'], ['work' => 'b']];
        $this->producer->invalidate($targets);
        self::assertFalse($this->consumer->processOne());
        $this->peer->rollBack();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        $this->producer->invalidate($targets, wake: false);
        self::assertFalse($this->consumer->processOne());
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        $this->producer->wake(['a', 'b', 'a']);
        $this->producer->wake(['b']);
        self::assertSame(2, $this->consumer->drain());
    }

    public function test_invalidation_while_wake_is_retiring_creates_a_successor_and_stale_delivery_is_harmless(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $delivery = $this->queue->reserve();
        $wake = $delivery->envelope->message;
        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM cache_refresh_wake WHERE id = ?', [$wake->id]);
        $this->producer->invalidate([$this->alice()]);
        $this->db->commit();
        ($this->worker)($wake, MessageContext::empty());
        $this->queue->acknowledge($delivery);
        self::assertSame(2, $this->consumer->drain());
        self::assertSame(0, $this->aliceCount());
    }

    public function test_failed_tag_rolls_back_its_writes_and_retries_without_blocking_another_tag(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->consumer->drain();
        $this->producer->invalidate([$this->alice()]);
        $this->counts->afterRead = static function (): void {
            throw new \RuntimeException('count failed');
        };
        self::assertTrue($this->consumer->processOne());
        self::assertFalse($this->db->fetchOne('SELECT total FROM daily_total'));
        self::assertSame('count failed', $this->db->fetchOne('SELECT last_error FROM cache_refresh_request'));
        $this->counts->afterRead = null;
        $this->producer->invalidate([['work' => 'daily', 'tag' => '{"username":"Bob","day":"2026-12-04"}']]);
        self::assertTrue($this->consumer->processOne());
        self::assertSame(['Bob'], $this->db->fetchFirstColumn('SELECT username FROM daily_total'));
        // Move both persisted deadlines forward to exercise the scheduled delivery without a wall-clock sleep.
        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        $this->db->executeStatement('UPDATE async_queue_messages SET available_at = now()');
        self::assertSame(1, $this->consumer->drain());
        self::assertSame(0, $this->aliceCount());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_wake'));
    }

    public function test_committing_a_page_keeps_a_whole_work_signal_received_inside_the_handler(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $this->cache->activate('daily', 'counts', 'all');
        $this->counts->afterRead = function (): void {
            $this->counts->afterRead = null;
            $this->producer->invalidate([['work' => 'daily']]);
        };

        self::assertTrue($this->consumer->processOne());
        self::assertSame(
            [false, true],
            $this->db->fetchFirstColumn('SELECT continuation FROM cache_refresh_request ORDER BY id'),
        );
        self::assertSame(bin2hex("Alice\0002026-12-03"), $this->cursor());
        self::assertSame(3, $this->consumer->drain());
        self::assertSame(1, $this->aliceCount());
    }

    public function test_a_whole_work_invalidation_during_a_pass_starts_another_pass_at_the_retained_cursor(): void
    {
        $handler = new class implements RefreshWork {
            public array $positions = [];

            public function refresh(string $key, ?string $cursor): RefreshProgress
            {
                $this->positions[] = $cursor;
                return match (count($this->positions)) {
                    1 => new RefreshProgress("\xFF\0", true),
                    2 => new RefreshProgress('', false),
                    default => new RefreshProgress($cursor, false),
                };
            }

            public function refreshTags(string $key, array $tags): void {}
        };
        $worker = $this->cache->worker(['scan' => $handler], maxPagesPerWake: 1);
        $this->cache->activate('scan', 'scan', 'all');
        for ($i = 0; $i < 3; ++$i) {
            $delivery = $this->queue->reserve();
            self::assertNotNull($delivery);
            $worker($delivery->envelope->message, MessageContext::empty());
            $this->queue->acknowledge($delivery);
            if (0 === $i) {
                $this->producer->invalidate([['work' => 'scan']]);
            }
        }
        self::assertSame([null, "\xFF\0", ''], $handler->positions);
        self::assertNull($this->queue->reserve());
    }

    public function test_redelivery_resumes_after_the_last_committed_page_and_yields_at_the_budget(): void
    {
        $handler = new class($this->db) implements SignedRefreshWork {
            private int $calls = 0;

            public function __construct(
                private Connection $db,
            ) {}

            public function signature(string $key): ?string
            {
                return ++$this->calls === 2 ? 'incompatible' : 'v1';
            }

            public function refresh(string $key, ?string $cursor): RefreshProgress
            {
                $next = (int) $cursor + 1;
                $this->db->executeStatement("INSERT INTO action VALUES (?, '2026-12-03')", [(string) $next]);
                return new RefreshProgress((string) $next, $next < 4);
            }

            public function refreshTags(string $key, array $tags): void {}
        };
        $this->cache->activate('scan', 'scan', 'all', 'v1');
        $worker = $this->cache->worker(['scan' => $handler], maxPagesPerWake: 2);
        $delivery = $this->queue->reserve();
        self::assertNotNull($delivery);
        $wake = $delivery->envelope->message;
        try {
            $worker($wake, MessageContext::empty());
            self::fail('The second page must reject the incompatible handler.');
        } catch (\LogicException $exception) {
            self::assertSame('Worker has an incompatible refresh definition.', $exception->getMessage());
        }

        $cursor = fn() => $this->peer->fetchOne("SELECT convert_from(cursor,'UTF8') FROM cache_refresh_work");
        self::assertSame('1', $cursor());
        self::assertSame(['1'], $this->peer->fetchFirstColumn('SELECT username FROM action'));
        $this->queue->release($delivery);
        $retry = $this->queue->reserve();
        self::assertNotNull($retry);
        self::assertSame($wake->id, $retry->envelope->message->id);
        $worker($retry->envelope->message, MessageContext::empty());
        self::assertSame('3', $cursor());
        $worker($wake, MessageContext::empty());
        self::assertSame('3', $cursor());
        $this->queue->acknowledge($retry);
        $next = $this->queue->reserve();
        self::assertNotNull($next);
        $worker($next->envelope->message, MessageContext::empty());
        $this->queue->acknowledge($next);
        self::assertSame('4', $cursor());
        self::assertSame(
            ['1', '2', '3', '4'],
            $this->peer->fetchFirstColumn('SELECT username FROM action ORDER BY username'),
        );
        self::assertNull($this->queue->reserve());
    }

    public function test_a_worker_cannot_retire_a_wake_shared_by_an_uncommitted_producer(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->peer->beginTransaction();
        $this->producer->invalidate([$this->alice()]);
        $this->db->executeStatement("SET lock_timeout = '10ms'");
        try {
            $this->consumer->processOne();
            self::fail('Wake retirement must wait for the producer.');
        } catch (DriverException $failure) {
            self::assertSame('55P03', $failure->getSQLState());
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_wake'));
        }
        $this->peer->commit();
        self::assertSame(2, $this->consumer->drain());
        self::assertSame(0, $this->aliceCount());
    }

    public function test_a_busy_work_excludes_only_its_own_workers(): void
    {
        $this->cache->activate('a', 'counts', 'a');
        $this->cache->activate('b', 'counts', 'b');
        $this->peer->beginTransaction();
        $this->peer->executeStatement("SELECT id FROM cache_refresh_work WHERE id = 'a' FOR NO KEY UPDATE");
        $this->db->executeStatement("SET lock_timeout = '10ms'");
        $first = $this->queue->reserve();
        $second = $this->queue->reserve();
        $deliveries = [];
        foreach ([$first, $second] as $delivery) {
            $deliveries[$delivery->envelope->message->work] = $delivery;
        }
        try {
            ($this->worker)($deliveries['a']->envelope->message, MessageContext::empty());
            self::fail('Concurrent workers must exclude each other on a single work.');
        } catch (DriverException $failure) {
            self::assertSame('55P03', $failure->getSQLState());
        }
        ($this->worker)($deliveries['b']->envelope->message, MessageContext::empty());
        $this->queue->acknowledge($deliveries['b']);
        $this->peer->commit();
        ($this->worker)($deliveries['a']->envelope->message, MessageContext::empty());
        $this->queue->acknowledge($deliveries['a']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        self::assertNull($this->queue->reserve());
    }

    public function test_a_single_batch_recalculates_all_distinct_tags_from_separate_invalidations(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->consumer->drain();
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->invalidate([$this->alice()]);
        $this->cache->invalidate([
            $this->alice(),
            ['work' => 'daily', 'tag' => '{"username":"Bob","day":"2026-12-04"}'],
        ]);
        self::assertSame(1, $this->consumer->drain());
        self::assertSame(
            ['Alice', 'Bob'],
            $this->db->fetchFirstColumn('SELECT username FROM daily_total ORDER BY username'),
        );
    }

    public function test_an_enqueue_failure_rolls_back_the_source_signal_and_wake_together(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->consumer->drain();
        // Force the existing PostgreSQL sender to reject the insert.
        $this->db->executeStatement('ALTER TABLE async_queue_messages ADD CHECK (false)');
        try {
            $this->peer->transactional(function (): void {
                $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
                $this->producer->invalidate([$this->alice()]);
            });
            self::fail('Wake enqueue must fail.');
        } catch (DriverException $failure) {
            self::assertSame('23514', $failure->getSQLState());
        }
        foreach (['action', 'cache_refresh_request', 'cache_refresh_wake'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM ' . $table));
        }
    }

    private function alice(): array
    {
        return ['work' => 'daily', 'tag' => '{"username":"Alice","day":"2026-12-03"}'];
    }

    private function aliceCount(): int
    {
        $total = $this->db->fetchOne("SELECT total FROM daily_total WHERE username = 'Alice'");
        self::assertNotFalse($total);
        return (int) $total;
    }

    private function cursor(): ?string
    {
        return $this->db->fetchOne("SELECT encode(cursor, 'hex') FROM cache_refresh_work WHERE id = 'daily'");
    }
}
