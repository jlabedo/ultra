<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ultra\CacheRefresh\RefreshExecutor;
use Ultra\CacheRefresh\RefreshInstance;
use Ultra\CacheRefresh\RefreshReceipt;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeCursor;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\DbalUnitOfWork;

final class PostgresCacheRefreshTest extends TestCase
{
    private SqlTrace $trace;
    private Connection $db;
    private Connection $peer;
    private string $schema;
    private DailyCounts $counts;
    private PostgresCacheRefresh $cache;
    private PostgresCacheRefresh $producer;
    private RefreshWorker $worker;

    public function test_tag_locks_survive_intermediate_flush_until_the_scope_commits(): void
    {
        $unit = new DbalUnitOfWork([], new DbalTransactionManager($this->db));
        $cache = new PostgresCacheRefresh($unit);
        $lock = function (): void {
            $this->peer->executeStatement("SET LOCAL lock_timeout = '20ms'");
            $this->producer->lockTags([$this->alice()]);
        };
        $unit->run(function () use ($cache, $unit, $lock): void {
            $cache->lockTags([$this->alice()]);
            $unit->flush();
            try {
                $this->peer->transactional($lock);
                self::fail('The tag lock was released before commit.');
            } catch (DriverException $failure) {
                self::assertSame('55P03', $failure->getSQLState());
            }
        });
        $this->peer->transactional($lock);
        self::assertFalse($this->db->isTransactionActive());
    }

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN for the cache refresh guarantees.');
        }
        $this->trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($this->trace)]);
        $this->db = PostgresConnectionSupport::connection($dsn, $configuration);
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
        $this->db->executeStatement('CREATE TABLE action (username text, day date)');
        $this->db->executeStatement(
            'CREATE TABLE daily_total (username text, day date, total bigint, PRIMARY KEY (username, day))',
        );
        $this->cache = new PostgresCacheRefresh(new DbalUnitOfWork([], new DbalTransactionManager($this->db)));
        $this->producer = new PostgresCacheRefresh(new DbalUnitOfWork([], new DbalTransactionManager($this->peer)));
        $this->counts = new DailyCounts($this->db);
        $this->worker = $this->cache->worker(['counts' => $this->counts]);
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_single_request_needs_only_selection_and_acknowledgement_on_the_queue(bool $tagged): void
    {
        $this->cache->activate('daily', 'counts', 'all', false);
        $this->cache->invalidate([$tagged ? $this->alice() : ['work' => 'daily']]);

        $this->processWithoutQueueReread();
        self::assertFalse($this->worker->processOne());
        if ($tagged) {
            self::assertSame(0, $this->aliceCount());
        }
    }

    public function test_a_continuation_needs_no_queue_reread_even_with_other_requests_pending(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->worker->processOne());
        $this->producer->invalidate([['work' => 'daily'], $this->alice()]);

        $this->processWithoutQueueReread();
        self::assertNull($this->cursor());
        self::assertSame(
            [false, false],
            $this->db->fetchFirstColumn('SELECT continuation FROM cache_refresh_request ORDER BY id'),
        );
        self::assertSame(3, $this->worker->drain());
        self::assertSame(1, $this->aliceCount());
    }

    private function processWithoutQueueReread(): void
    {
        $this->trace->clear();

        self::assertTrue($this->worker->processOne());
        $queueStatements = array_filter(
            array_column($this->trace->entries(), 'sql'),
            static fn(?string $sql): bool => str_contains($sql ?? '', 'cache_refresh_request'),
        );
        self::assertCount(2, $queueStatements);
    }

    public function test_a_worker_can_drain_one_family_without_processing_other_families(): void
    {
        $worker = $this->cache->worker(['counts' => $this->counts, 'unrelated' => $this->counts]);
        $this->cache->activate('other', 'unrelated', 'key');
        $this->cache->activate('daily', 'counts', 'all');

        self::assertSame(1, $worker->drain('counts'));
        self::assertFalse($worker->processOne('counts'));
        self::assertSame(1, $worker->drain());
        self::assertFalse($worker->processOne());
    }

    public function test_a_serialized_receipt_waits_for_selected_families_until_the_worker_commits(): void
    {
        $this->cache->activate('daily', 'counts', 'daily');
        $this->cache->activate('other', 'summary', 'other');
        $worker = $this->cache->worker(['counts' => $this->counts, 'summary' => $this->counts]);
        $worker->drain();

        $capture = $this->producer->tracking()->capture(fn() => $this->peer->transactional(function (): int {
            $rows = $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
            $this->producer->invalidateInTransaction([$this->alice(), ['work' => 'other']]);

            return $rows;
        }), expect: ['counts', 'summary', 'unaffected']);
        self::assertSame(1, $capture->result);
        self::assertNotNull($capture->receipt);
        $receipt = RefreshReceipt::fromString($capture->receipt->toString());
        $tracking = $this->cache->tracking();

        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0, only: ['unaffected']));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 1));
        $this->counts->afterRead = function () use ($receipt): void {
            self::assertSame(RefreshWaitResult::TimedOut, $this->producer->tracking()->await(
                $receipt,
                0,
                only: ['counts'],
            ));
            self::assertFalse($this->peer->fetchOne('SELECT total FROM daily_total'));
            $this->producer->invalidate([['work' => 'daily']]);
        };
        self::assertTrue($worker->processOne('counts'));
        $this->counts->afterRead = null;

        self::assertSame(1, $this->aliceCount());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0, only: ['counts']));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        self::assertTrue($worker->processOne('summary'));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        self::assertSame(1, $worker->drain('summary'));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
        self::assertTrue($worker->processOne('counts'));
        $this->expectException(\InvalidArgumentException::class);
        $tracking->await($receipt, 0, only: ['outside-capture']);
    }

    public function test_on_demand_wait_runs_only_work_linked_to_the_selected_receipt_families(): void
    {
        $worker = $this->cache->worker(['counts' => $this->counts, 'summary' => $this->counts]);
        $this->cache->activate('daily', 'counts', 'daily');
        $this->cache->activate('unrelated', 'counts', 'unrelated');
        $this->cache->activate('other', 'summary', 'other');
        $worker->drain();
        $this->cache->invalidate([['work' => 'unrelated']]);
        $tracking = $worker->tracking();
        $capture = $tracking->capture(fn() => $this->db->transactional(function (): void {
            $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
            $this->cache->invalidateInTransaction([$this->alice(), ['work' => 'other']]);
        }), expect: ['counts', 'summary']);
        self::assertNotNull($capture->receipt);
        $receipt = RefreshReceipt::fromString($capture->receipt->toString());

        self::assertSame(RefreshWaitResult::TimedOut, $this->cache->tracking()->await($receipt, 5));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        self::assertFalse($this->peer->fetchOne('SELECT total FROM daily_total'));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 500, only: ['counts']));
        self::assertSame(1, (int) $this->peer->fetchOne('SELECT total FROM daily_total'));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 500, only: ['counts']));
        self::assertSame(
            ['other', 'unrelated'],
            $this->peer->fetchFirstColumn('SELECT work FROM cache_refresh_request ORDER BY work'),
        );
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 500));
        self::assertSame(['unrelated'], $this->peer->fetchFirstColumn('SELECT work FROM cache_refresh_request'));
    }

    public function test_on_demand_wait_finishes_an_earlier_traversal_and_its_own_continuation(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->worker->processOne());
        $tracking = $this->worker->tracking();
        $capture = $this->cache->tracking()->capture(fn() => $this->db->transactional(function (): void {
            $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
            $this->cache->invalidateInTransaction([['work' => 'daily']]);
        }), expect: ['counts']);
        self::assertNotNull($capture->receipt);
        self::assertSame(1, $this->aliceCount());

        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 500));
        self::assertSame(2, $this->aliceCount());
        self::assertSame(0, $this->worker->drain());
    }

    public function test_on_demand_wait_skips_a_locked_work_and_respects_its_retry_deadline(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->worker->drain();
        $tracking = $this->worker->tracking();
        $capture = $this->producer->tracking()->capture(
            fn() => $this->producer->invalidate([$this->alice()]),
            expect: ['counts'],
        );
        self::assertNotNull($capture->receipt);

        $this->peer->transactional(function () use ($capture, $tracking): void {
            $this->peer->fetchOne("SELECT id FROM cache_refresh_work WHERE id = 'daily' FOR NO KEY UPDATE");
            self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 25));
            self::assertFalse($this->peer->fetchOne('SELECT total FROM daily_total'));
        });

        $attempts = 0;
        $this->counts->afterRead = static function () use (&$attempts): void {
            ++$attempts;
            throw new \RuntimeException('count failed');
        };
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 100));
        self::assertSame(1, $attempts);
        self::assertFalse($this->peer->fetchOne('SELECT total FROM daily_total'));
        $this->counts->afterRead = null;
        $this->producer->invalidate([['work' => 'daily', 'tag' => '{"username":"Bob","day":"2026-12-04"}']]);
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 25));
        self::assertFalse($this->peer->fetchOne('SELECT total FROM daily_total'));

        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 500));
    }

    public function test_on_demand_wait_starts_no_further_batch_after_the_deadline(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $tracking = $this->worker->tracking();
        $capture = $tracking->capture(fn() => $this->cache->activate('daily', 'counts', 'all'), expect: ['counts']);
        self::assertNotNull($capture->receipt);
        $started = 0;
        $this->counts->afterRead = static function () use (&$started): void {
            ++$started;
            usleep(200_000);
        };

        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 100));
        self::assertSame(1, $started);
        self::assertSame(['Alice'], $this->peer->fetchFirstColumn('SELECT username FROM daily_total'));
        $this->counts->afterRead = null;
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 500));
    }

    public function test_a_receipt_is_unknown_if_the_source_rolls_back(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->worker->drain();

        $this->peer->beginTransaction();
        try {
            $capture = $this->producer->tracking()->capture(
                fn() => $this->producer->invalidateInTransaction([$this->alice()]),
                expect: ['counts'],
            );
            self::assertNotNull($capture->receipt);
            self::assertSame(RefreshWaitResult::Unknown, $this->cache->tracking()->await($capture->receipt, 0));
        } finally {
            $this->peer->rollBack();
        }
        self::assertFalse($this->worker->processOne());
        self::assertSame(RefreshWaitResult::Unknown, $this->cache->tracking()->await($capture->receipt, 0));
        self::assertNull(
            $this->producer
                ->tracking()
                ->capture(fn() => $this->producer->invalidate([$this->alice()]), expect: ['other'])
                ->receipt,
        );
    }

    public function test_a_failed_source_and_an_uncommitted_retry_keep_the_dependent_receipt_pending(): void
    {
        $this->cache->activate('source', 'facts', 'all');
        $tracking = $this->producer->tracking();
        $receipt = $tracking->capture(fn() => $this->producer->activate(
            'daily',
            'counts',
            'all',
        ), expect: ['counts'])->receipt;
        self::assertNotNull($receipt);
        $worker = $this->cache->worker([
            'facts' => $this->counts,
            'counts' => $this->counts,
        ], dependencies: ['counts' => ['facts']]);
        $this->counts->afterRead = static function (): void {
            throw new \RuntimeException('Retry source');
        };
        self::assertTrue($worker->processOne('facts'));
        $this->counts->afterRead = null;
        self::assertFalse($worker->processOne('counts'));
        self::assertSame(RefreshWaitResult::TimedOut, $worker->tracking()->await($receipt, 20));

        $this->db->executeStatement("UPDATE cache_refresh_request SET retry_at = now() WHERE work = 'source'");
        $other = $this->producer->worker(['counts' => new DailyCounts($this->peer)], dependencies: ['counts' => [
            'facts',
        ]]);
        $this->db->transactional(static function () use ($worker, $other): void {
            self::assertTrue($worker->processOne('facts'));
            self::assertFalse($other->processOne());
        });
        self::assertTrue($other->processOne());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
    }

    public function test_a_write_racing_the_first_page_is_corrected_after_the_initial_retry_and_continuation(): void
    {
        $instance = new RefreshInstance('counts', 'all', 'daily');
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $cover = fn() => $this->producer->coverByInitialTraversal([$instance]);
        $tracking = $this->producer->tracking();
        $receipt = $tracking->capture(fn() => $this->peer->transactional($cover), expect: ['counts'])->receipt;
        self::assertNotNull($receipt);
        $this->peer->transactional(function () use ($cover): void {
            self::assertSame(['daily' => true], $cover());
            self::assertFalse($this->worker->processOne());
        });
        $this->counts->afterRead = function () use ($cover): void {
            $this->counts->afterRead = null;
            $this->peer->transactional(function () use ($cover): void {
                $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
                if ([] === $cover()) {
                    $this->producer->invalidateInTransaction([$this->alice()]);
                }
            });
        };
        self::assertTrue($this->worker->processOne());
        self::assertSame(1, $this->aliceCount());
        $this->counts->afterRead = static function (): void {
            throw new \RuntimeException('Retry continuation');
        };
        self::assertTrue($this->worker->processOne());
        $this->counts->afterRead = null;
        self::assertFalse($this->worker->processOne());
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now() WHERE continuation');
        self::assertTrue($this->worker->processOne());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
        self::assertSame(1, $this->aliceCount());
        self::assertSame(1, $this->worker->drain());
        self::assertSame(2, $this->aliceCount());
    }

    public function test_targeted_refresh_interleaves_with_initial_fill_without_moving_its_binary_cursor(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->activate('daily', 'counts', 'all');
        $this->counts->afterRead = function (): void {
            $this->counts->afterRead = null;
            $this->peer->transactional(function (): void {
                self::assertSame([], $this->producer->ensureWorks([new RefreshInstance('counts', 'all', 'daily')]));
                $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
                $this->producer->invalidate([$this->alice(), $this->alice()]);
            });
        };
        self::assertTrue($this->worker->processOne());
        $cursor = $this->cursor();
        self::assertSame(bin2hex("Alice\0002026-12-03"), $cursor);
        self::assertSame(1, $this->aliceCount());
        $this->cache->activate('daily', 'counts', 'all');
        self::assertTrue($this->worker->processOne());
        self::assertSame(2, $this->aliceCount());
        self::assertSame($cursor, $this->cursor());
        self::assertSame(2, $this->worker->drain());
        self::assertNull($this->cursor());
        self::assertSame(1, (int) $this->db->fetchOne("SELECT total FROM daily_total WHERE username = 'Bob'"));
    }

    public function test_registering_instances_does_not_wait_for_a_locked_existing_work(): void
    {
        $this->cache->activate('north', 'accounts', 'region/north');
        $this->cache->activate('south', 'accounts', 'region/south');
        $this->cache->activate('other', 'counts', 'daily');
        $this->peer->beginTransaction();
        try {
            $this->peer->fetchOne("SELECT id FROM cache_refresh_work WHERE id = 'north' FOR UPDATE");
            $created = $this->db->transactional(fn(): array => $this->cache->ensureWorks([
                new RefreshInstance('accounts', 'region/north', 'north'),
                new RefreshInstance('accounts', 'region/south', 'south'),
                new RefreshInstance('accounts', 'region/west', 'west'),
            ]));
            self::assertSame(['west' => true], $created);
        } finally {
            $this->peer->rollBack();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_registration_locks_the_same_scopes_as_the_worker_until_commit(bool $existing): void
    {
        $work = new RefreshInstance('daily');
        if ($existing) {
            $this->cache->activate($work->id, $work->family, $work->key);
        }
        $targets = [['work' => $work->id, 'tag' => 'Alice'], ['work' => $work->id, 'tag' => 'Bob']];
        $this->peer->executeStatement("SET lock_timeout = '30ms'");
        $this->db->transactional(function () use ($work, $targets, $existing): void {
            self::assertSame($existing ? [] : [$work->id => true], $this->cache->ensureWorks([$work], $targets));
            foreach ($targets as $target) {
                try {
                    $this->peer->transactional(fn() => $this->producer->lockTags([$target]));
                    self::fail('A competing worker acquired the producer lock.');
                } catch (DriverException $failure) {
                    self::assertSame('55P03', $failure->getSQLState());
                }
            }
        });
        $this->peer->transactional(fn() => $this->producer->lockTags($targets));
    }

    public function test_workers_only_process_committed_invalidations_and_duplicate_targets_are_appended_once(): void
    {
        foreach (['a', 'b'] as $work) {
            $this->cache->activate($work, 'counts', $work);
        }
        self::assertSame(2, $this->worker->drain());
        $this->peer->beginTransaction();
        $targets = [['work' => 'a'], ['work' => 'b'], ['work' => 'b']];
        $this->producer->invalidate($targets);
        self::assertFalse($this->worker->processOne());
        $this->peer->rollBack();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        $this->producer->invalidate($targets);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
        self::assertSame(2, $this->worker->drain());
    }

    public function test_failed_buffered_refresh_keeps_the_request_and_clears_work_before_retry(): void
    {
        $participant = new class implements \Ultra\UnitOfWork\UnitOfWorkParticipant {
            public bool $pending = false;
            public bool $fail = true;

            public function hasPendingChanges(): bool
            {
                return $this->pending;
            }

            public function flush(): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('flush failed');
                }
                $this->pending = false;
            }

            public function clear(): void
            {
                $this->pending = false;
            }
        };
        $unit = new DbalUnitOfWork($participant, new DbalTransactionManager($this->db));
        $cache = new PostgresCacheRefresh($unit);
        $worker = $cache->worker(['counts' => $this->counts]);
        $cache->activate('daily', 'counts', 'all', false);
        $cache->invalidate([$this->alice()]);
        $this->counts->afterRead = static function () use ($participant): void {
            $participant->pending = true;
        };
        self::assertTrue($worker->processOne());
        self::assertFalse($participant->pending);
        self::assertFalse($this->db->fetchOne('SELECT total FROM daily_total'));
        self::assertSame('flush failed', $this->db->fetchOne('SELECT last_error FROM cache_refresh_request'));
        $participant->fail = false;
        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        self::assertTrue($worker->processOne());
        self::assertSame(0, $this->aliceCount());
        self::assertFalse($worker->processOne());
    }

    public function test_failed_tag_rolls_back_its_writes_and_retries_without_blocking_another_tag(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->worker->drain();
        $capture = $this->producer->tracking()->capture(
            fn() => $this->producer->invalidate([$this->alice()]),
            expect: ['counts'],
        );
        self::assertNotNull($capture->receipt);
        $this->counts->afterRead = static function (): void {
            throw new \RuntimeException('count failed');
        };
        self::assertTrue($this->worker->processOne());
        self::assertFalse($this->db->fetchOne('SELECT total FROM daily_total'));
        self::assertSame('count failed', $this->db->fetchOne('SELECT last_error FROM cache_refresh_request'));
        self::assertSame(RefreshWaitResult::TimedOut, $this->producer->tracking()->await($capture->receipt, 0));
        $this->counts->afterRead = null;
        $this->producer->invalidate([['work' => 'daily', 'tag' => '{"username":"Bob","day":"2026-12-04"}']]);
        self::assertTrue($this->worker->processOne());
        self::assertSame(['Bob'], $this->db->fetchFirstColumn('SELECT username FROM daily_total'));
        self::assertFalse($this->worker->processOne());
        // Make the persisted retry eligible without a wall-clock sleep.
        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        self::assertSame(1, $this->worker->drain());
        self::assertSame(0, $this->aliceCount());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    public function test_committing_a_page_keeps_a_whole_work_signal_received_inside_the_handler(): void
    {
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
        $this->cache->activate('daily', 'counts', 'all');
        $this->counts->afterRead = function (): void {
            $this->counts->afterRead = null;
            $this->producer->invalidate([['work' => 'daily']]);
        };

        self::assertTrue($this->worker->processOne());
        self::assertSame(
            [false, true],
            $this->db->fetchFirstColumn('SELECT continuation FROM cache_refresh_request ORDER BY id'),
        );
        self::assertSame(bin2hex("Alice\0002026-12-03"), $this->cursor());
        self::assertSame(3, $this->worker->drain());
        self::assertSame(1, $this->aliceCount());
    }

    public function test_completed_traversal_requires_a_retained_cursor_without_a_continuation_for_its_work(): void
    {
        $handler = $this->createStub(Traversal::class);
        $handler->method('traverse')->willReturn(
            new TraversalResult('page', true),
            new TraversalResult('', false),
            new TraversalResult('other page', true),
        );
        $worker = $this->cache->worker(['scan' => $handler]);
        self::assertFalse($this->producer->hasCompletedTraversal('scan'));
        self::assertFalse($this->producer->isUpToDate('scan'));
        $this->cache->activate('scan', 'scan', 'all', schedule: false);
        self::assertFalse($this->producer->isUpToDate('scan'));
        $this->cache->invalidate([['work' => 'scan']]);
        self::assertFalse($this->producer->hasCompletedTraversal('scan'));
        self::assertFalse($this->producer->isUpToDate('scan'));
        self::assertTrue($worker->processOne());
        self::assertFalse($this->producer->hasCompletedTraversal('scan'));
        self::assertFalse($this->producer->isUpToDate('scan'));
        self::assertTrue($worker->processOne());
        self::assertTrue($this->producer->hasCompletedTraversal('scan'));

        $this->cache->activate('other', 'scan', 'other');
        self::assertTrue($worker->processOne());
        self::assertTrue($this->producer->isUpToDate('scan'));
        $this->cache->invalidate([['work' => 'scan']]);
        self::assertFalse($this->producer->isUpToDate('scan'));
        self::assertTrue($this->producer->hasCompletedTraversal('scan'));
        self::assertFalse($this->producer->hasCompletedTraversal('other'));
    }

    public function test_a_deferred_correction_keeps_the_work_stale_until_retry_succeeds(): void
    {
        $handler = $this->createStub(RefreshWork::class);
        $handler->method('traverse')->willReturn(new TraversalResult('', false));
        $handler->method('refreshScopes')->willThrowException(new \RuntimeException('Retry later'));
        $worker = $this->cache->worker(['scan' => $handler]);
        $this->cache->activate('scan', 'scan', 'all');
        self::assertTrue($worker->processOne());
        self::assertTrue($this->producer->isUpToDate('scan'));
        $this->cache->invalidate([['work' => 'scan', 'tag' => 'Alice']]);
        self::assertTrue($worker->processOne());
        self::assertFalse($this->producer->isUpToDate('scan'));

        $this->db->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        $retry = $this->createStub(TargetedRefresh::class);
        $retry->method('refreshScopes')->willReturn(new ScopeResult());
        self::assertTrue($this->cache->worker(['scan' => $retry])->processOne());
        self::assertTrue($this->producer->isUpToDate('scan'));
    }

    public function test_a_whole_work_invalidation_during_a_pass_starts_another_pass_at_the_retained_cursor(): void
    {
        $handler = new class implements Traversal {
            public array $positions = [];

            public function traverse(TraversalContext $pass): TraversalResult
            {
                $this->positions[] = $pass->cursor;
                return match (count($this->positions)) {
                    1 => new TraversalResult("\xFF\0", true),
                    2 => new TraversalResult('', false),
                    default => new TraversalResult($pass->cursor, false),
                };
            }
        };
        $worker = $this->cache->worker(['scan' => $handler]);
        $this->cache->activate('scan', 'scan', 'all');
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($worker->processOne());
            if (0 === $i) {
                $this->producer->invalidate([['work' => 'scan']]);
            }
        }
        self::assertSame([null, "\xFF\0", ''], $handler->positions);
        self::assertFalse($worker->processOne());
    }

    public function test_a_restarted_worker_resumes_after_the_last_committed_page(): void
    {
        $handler = new class($this->db) implements Traversal {
            public function __construct(
                private Connection $db,
            ) {}

            public function traverse(TraversalContext $pass): TraversalResult
            {
                $next = (int) $pass->cursor + 1;
                $this->db->executeStatement("INSERT INTO action VALUES (?, '2026-12-03')", [(string) $next]);
                return new TraversalResult((string) $next, $next < 4);
            }
        };
        $this->cache->activate('scan', 'scan', 'all');
        $worker = $this->cache->worker(['scan' => $handler]);
        self::assertTrue($worker->processOne());

        $cursor = fn() => $this->peer->fetchOne("SELECT convert_from(cursor,'UTF8') FROM cache_refresh_work");
        self::assertSame('1', $cursor());
        self::assertSame(['1'], $this->peer->fetchFirstColumn('SELECT username FROM action'));
        $restarted = $this->cache->worker(['scan' => $handler]);
        self::assertSame(3, $restarted->drain());
        self::assertSame('4', $cursor());
        self::assertSame(
            ['1', '2', '3', '4'],
            $this->peer->fetchFirstColumn('SELECT username FROM action ORDER BY username'),
        );
        self::assertFalse($restarted->processOne());
    }

    public function test_an_uncommitted_invalidation_does_not_block_the_worker_and_is_discovered_after_commit(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->peer->beginTransaction();
        $this->producer->invalidate([$this->alice()]);
        $this->db->executeStatement("SET lock_timeout = '10ms'");

        self::assertTrue($this->worker->processOne());
        self::assertFalse($this->worker->processOne());
        $this->peer->commit();

        self::assertTrue($this->worker->processOne());
        self::assertSame(0, $this->aliceCount());
        self::assertFalse($this->worker->processOne());
    }

    public function test_a_busy_work_excludes_only_its_own_workers(): void
    {
        $this->cache->activate('a', 'counts', 'a');
        $this->cache->activate('b', 'counts', 'b');
        $this->peer->beginTransaction();
        $this->peer->fetchOne("SELECT id FROM cache_refresh_work WHERE id = 'a' FOR NO KEY UPDATE");
        $this->db->executeStatement("SET lock_timeout = '10ms'");

        self::assertTrue($this->worker->processOne());
        self::assertSame(['a'], $this->db->fetchFirstColumn('SELECT work FROM cache_refresh_request'));
        self::assertFalse($this->worker->processOne());

        $this->peer->commit();
        self::assertTrue($this->worker->processOne());
        self::assertFalse($this->worker->processOne());
    }

    public function test_a_single_batch_recalculates_all_distinct_tags_from_separate_invalidations(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->worker->drain();
        $this->db->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03'), ('Bob','2026-12-04')");
        $this->cache->invalidate([$this->alice()]);
        $this->cache->invalidate([
            $this->alice(),
            ['work' => 'daily', 'tag' => '{"username":"Bob","day":"2026-12-04"}'],
        ]);
        self::assertSame(1, $this->worker->drain());
        self::assertSame(
            ['Alice', 'Bob'],
            $this->db->fetchFirstColumn('SELECT username FROM daily_total ORDER BY username'),
        );
    }

    public function test_registering_another_instance_preserves_failed_requests_receipts_and_retries(): void
    {
        $this->cache->activate('daily', 'counts', 'all', schedule: false);
        $tracking = $this->cache->tracking();
        $receipt = $tracking->capture(fn() => $this->cache->invalidate([$this->alice()]), expect: ['counts'])->receipt;
        self::assertNotNull($receipt);
        $this->counts->afterRead = static fn() => throw new \RuntimeException('Retry this tag.');
        self::assertTrue($this->worker->processOne());
        $this->counts->afterRead = null;
        $retry = 'SELECT failures, retry_at, last_error FROM cache_refresh_request WHERE tag IS NOT NULL';
        $before = $this->db->fetchAssociative($retry);

        $this->db->transactional(function (): void {
            $this->cache->ensureWorks([
                new RefreshInstance('counts', 'all', 'daily'),
                new RefreshInstance('counts', 'other'),
            ]);
        });
        self::assertSame($before, $this->db->fetchAssociative($retry));
        self::assertSame('daily', $this->db->fetchOne('SELECT work FROM cache_refresh_request'));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        $this->db->executeStatement("UPDATE cache_refresh_request SET retry_at = '-infinity' WHERE tag IS NOT NULL");
        self::assertTrue($this->worker->processOne());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    public function test_tag_cursors_and_receipts_commit_ahead_of_the_follow_up_traversal(): void
    {
        $handler = new class implements RefreshWork {
            public function traverse(TraversalContext $pass): TraversalResult
            {
                if (null === $pass->cursor) {
                    return new TraversalResult("\0start", false);
                }
                TestCase::assertSame("\xFF", $pass->lockScopes(['7'])[0]->cursor);
                return new TraversalResult('end', false, [new ScopeCursor('7', null)]);
            }

            public function refreshScopes(ScopeBatch $batch): ScopeResult
            {
                TestCase::assertSame(['7'], $batch->identifiers());
                TestCase::assertSame("\0start", $batch->globalCursor);
                return new ScopeResult([new ScopeCursor('7', "\xFF")], scheduleTraversal: true);
            }
        };
        $worker = $this->cache->worker(['incremental' => $handler]);
        $this->cache->activate('incremental', 'incremental', 'all');
        self::assertTrue($worker->processOne());
        $tracking = $this->cache->tracking();
        $receipt = $tracking->capture(fn() => $this->cache->invalidate([[
            'work' => 'incremental',
            'tag' => '7',
        ]]), expect: ['incremental'])->receipt;
        self::assertNotNull($receipt);
        self::assertTrue($this->producer->hasCompletedTraversal('incremental'));
        self::assertFalse($this->producer->isUpToDate('incremental'));
        self::assertTrue($worker->processOne());
        self::assertSame([7 => "\xFF"], $this->producer->tagCursors('incremental', ['7']));
        self::assertSame(["\0start", [7 => "\xFF"]], $this->producer->loadCursors('incremental', ['7', '07']));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
        self::assertFalse($this->producer->isUpToDate('incremental'));
        self::assertTrue($worker->processOne());
        self::assertTrue($this->producer->isUpToDate('incremental'));
        self::assertSame('end', $this->producer->loadCursor('incremental'));
        self::assertSame([], $this->producer->tagCursors('incremental', ['7']));
    }

    public function test_an_invalidation_failure_rolls_back_the_source_write(): void
    {
        $this->cache->activate('daily', 'counts', 'all');
        $this->worker->drain();
        $this->db->executeStatement('ALTER TABLE cache_refresh_request ADD CHECK (false)');
        try {
            $this->peer->transactional(function (): void {
                $this->peer->executeStatement("INSERT INTO action VALUES ('Alice','2026-12-03')");
                $this->producer->invalidate([$this->alice()]);
            });
            self::fail('Invalidation must fail.');
        } catch (DriverException $failure) {
            self::assertSame('23514', $failure->getSQLState());
        }
        foreach (['action', 'cache_refresh_request'] as $table) {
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

    public function test_two_keys_can_refresh_the_same_scope_concurrently_and_resume_independently(): void
    {
        $handler = new ScopeHistory();
        $worker = $this->cache->worker(['family' => $handler]);
        $peer = $this->producer->worker(['family' => $handler]);
        foreach (['a', 'b'] as $key) {
            $this->cache->activate('work-' . $key, 'family', $key, schedule: false);
            $this->cache->invalidate([
                ['work' => 'work-' . $key, 'tag' => '1'],
                ['work' => 'work-' . $key, 'tag' => '01'],
            ]);
        }
        $this->db->transactional(static function () use ($worker, $peer): void {
            self::assertTrue($worker->processOne());
            self::assertTrue($peer->processOne());
        });
        foreach (['a', 'b'] as $key) {
            for ($i = 0; $i < 2; ++$i) {
                $this->cache->invalidate([
                    ['work' => 'work-' . $key, 'tag' => '1'],
                    ['work' => 'work-' . $key, 'tag' => '01'],
                ]);
                self::assertTrue($worker->processOne());
            }
            self::assertSame(
                [
                    ['1' => null, '01' => null],
                    ['1' => $key . "\0", '01' => ''],
                    ['1' => $key . "\0", '01' => null],
                ],
                $handler->seen[$key],
            );
        }
    }

    public function test_a_traversal_cannot_commit_output_or_progress_for_an_unlocked_scope(): void
    {
        $handler = $this->createMock(Traversal::class);
        $lock = false;
        $handler
            ->expects(self::exactly(2))
            ->method('traverse')
            ->willReturnCallback(function (TraversalContext $pass) use (&$lock): TraversalResult {
                $pass->lockScopes([$lock ? 'Alice' : 'Bob']);
                $this->db->executeStatement("INSERT INTO daily_total VALUES ('Alice', '2026-12-03', 1)");
                return new TraversalResult('done', false, [new ScopeCursor('Alice', 'updated')]);
            });
        $this->cache->activate('daily', 'counts', 'all');
        $worker = $this->cache->worker(['counts' => $handler]);
        self::assertTrue($worker->processOne());
        self::assertSame(
            'Cannot update an unlocked scope.',
            $this->db->fetchOne('SELECT last_error FROM cache_refresh_request'),
        );
        self::assertNull($this->cache->loadCursor('daily'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM daily_total'));

        $lock = true;
        $this->db->executeStatement("UPDATE cache_refresh_request SET retry_at = '-infinity'");
        self::assertTrue($worker->processOne());
        self::assertSame('done', $this->cache->loadCursor('daily'));
        self::assertSame(1, $this->aliceCount());
    }

    #[TestWith([false], 'child write failure')]
    #[TestWith([true], 'scope locked by a concurrent transaction')]
    public function test_a_child_failure_rolls_back_the_worker_chain_and_retries_the_original_request(bool $locked): void
    {
        $this->cache->activate('parent', 'source', 'key', schedule: false);
        $this->cache->activate('child', 'derived', 'key', schedule: false);
        $child = $this->createMock(TargetedRefresh::class);
        $child
            ->expects(self::exactly($locked ? 1 : 2))
            ->method('refreshScopes')
            ->willReturnCallback(function (): ScopeResult {
                $this->db->executeStatement("INSERT INTO daily_total VALUES ('Alice', '2026-12-03', 1)");
                return new ScopeResult();
            });
        if (!$locked) {
            $this->db->executeStatement('ALTER TABLE daily_total ADD CONSTRAINT unavailable CHECK (false)');
        }
        $executor = new RefreshExecutor($this->cache, new RefreshInstance('derived', 'key', 'child'), $child);
        $parent = $this->createMock(TargetedRefresh::class);
        $parent
            ->expects(self::exactly(2))
            ->method('refreshScopes')
            ->willReturnCallback(function (ScopeBatch $batch) use ($executor): ScopeResult {
                $this->db->executeStatement("INSERT INTO action VALUES ('Alice', '2026-12-03')");
                $this->cache->pending()->enqueue('child', $batch->identifiers(), $executor);
                return new ScopeResult([new ScopeCursor('Alice', 'complete')]);
            });
        $tracking = $this->cache->tracking();
        $receipt = $tracking->capture(fn() => $this->cache->invalidate([[
            'work' => 'parent',
            'tag' => 'Alice',
        ]]), expect: ['source'])->receipt;
        self::assertNotNull($receipt);
        $this->peer->transactional(function () use ($locked, $parent, $executor): void {
            if ($locked) {
                $this->producer->lockTags($executor->locks(['Alice']));
                $this->db->executeStatement("SET lock_timeout = '30ms'");
            }
            self::assertTrue($this->cache->worker(['source' => $parent])->processOne());
        });
        self::assertSame(
            ['parent'],
            $this->db->fetchFirstColumn('SELECT work FROM cache_refresh_request WHERE failures = 1'),
        );
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM action'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM cache_refresh_tag_cursor'));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        self::assertFalse($this->cache->pending()->hasPendingChanges());

        if (!$locked) {
            $this->db->executeStatement('ALTER TABLE daily_total DROP CONSTRAINT unavailable');
        }
        $this->db->executeStatement("UPDATE cache_refresh_request SET retry_at = '-infinity'");
        self::assertTrue($this->cache->worker(['source' => $parent])->processOne());
        self::assertSame(1, $this->aliceCount());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM action'));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
    }
}
