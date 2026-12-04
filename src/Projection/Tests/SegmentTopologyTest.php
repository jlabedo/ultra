<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\MessageContext;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\Command\ProjectionSegmentsCommand;
use Ultra\Projection\InMemory\InMemoryProjectionRefresh;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionMode;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\AsyncModeProjection;
use Ultra\Projection\Tests\Support\ModeProjection;
use Ultra\Projection\Tests\Support\ProjectionModeFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\Concurrent\Cluster;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;

require_once __DIR__ . '/Support/ProjectionModes.php';

final class SegmentTopologyTest extends ProjectionTestCase
{
    #[DataProvider('backends')]
    public function test_merge_and_resplit_resume_each_subrange_from_its_own_checkpoint(string $backend): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Asynchronous);
        $id = $f->runtime->projectionId();
        $left = self::courseIdInBucketRange(0, 63);
        $right = self::courseIdInBucketRange(128, 255);
        $f->store->append([self::courseCreatedEvent($left, 'before')]);
        self::assertSame(1, $f->rebuilder->catchUp($f->runtime, 1));
        $f->store->append([self::courseCreatedEvent($left, 'left'), self::courseCreatedEvent($right, 'right')]);
        $command = new CommandTester(new ProjectionSegmentsCommand($f->refresh));
        self::assertSame(0, $command->execute([
            'operation' => 'split',
            'projection-id' => $id,
            'from' => '0',
            'to' => '255',
        ]));
        // Drain any retired wake and stop as soon as one child advanced.
        if ($f->refresh instanceof InMemoryProjectionRefresh) {
            self::assertTrue($f->refresh->processOne());
        } else {
            $queue = new PostgresProjectionImplementation($f->fixture->connection)->createRefreshQueue(
                new UltraNormalizer(),
            );
            $worker = $f->refresh->worker();
            while (count($f->projection->names()) < 2) {
                $delivery = $queue->reserve();
                self::assertNotNull($delivery);
                $worker($delivery->envelope->message, MessageContext::empty());
                $queue->acknowledge($delivery);
            }
        }
        self::assertCount(2, $f->projection->names());
        self::assertSame(0, $command->execute([
            'operation' => 'merge',
            'projection-id' => $id,
            'from' => '0',
            'to' => '255',
        ]));
        $f->refresh->activate($id);
        $f->store->append([self::courseCreatedEvent($left, 'left-2'), self::courseCreatedEvent($right, 'right-2')]);
        $f->refresh->split($id, 0, 255);
        $f->refresh->split($id, 0, 127);
        $f->refresh->merge($id, 64, 255);
        self::assertSame(3, $f->rebuilder->catchUp($f->runtime, 1));
        self::assertEqualsCanonicalizing(['before', 'left', 'right', 'left-2', 'right-2'], $f->projection->names());
        self::assertSame(0, $f->rebuilder->catchUp($f->runtime, 1));
    }

    #[DataProvider('backends')]
    public function test_invalid_merge_leaves_the_layout_and_pending_work_intact(string $backend): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Asynchronous);
        $id = $f->runtime->projectionId();
        $f->refresh->split($id, 0, 255);
        try {
            $f->refresh->merge($id, 64, 255);
            self::fail('A merge must exactly cover whole segments.');
        } catch (\InvalidArgumentException) {
            $f->refresh->merge($id, 0, 255);
        }
        $f->store->append([self::courseCreatedEvent('A', 'after')]);
        self::assertSame(1, $f->rebuilder->catchUp($f->runtime));
    }

    #[DataProvider('backends')]
    public function test_projection_names_sharing_a_prefix_have_independent_segment_layouts(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $orders = new OrdersProjection();
        $nested = new NestedOrdersProjection();
        $nestedId = 'orders:0-127_%';
        $catalog = new ProjectionCatalog(
            new ProjectionRuntime($orders, new UltraNormalizer()),
            new ProjectionRuntime($nested, new UltraNormalizer()),
        );
        $refresh = $fixture->refresh($catalog);
        $refresh->split($nestedId, 0, 255);
        $refresh->split('orders', 0, 255);
        $refresh->merge('orders', 0, 255);
        $refresh->split($nestedId, 0, 127);
        new ProjectingEventStore($fixture->store, $refresh)->append([self::courseCreatedEvent('A', 'created')]);
        if ($refresh instanceof InMemoryProjectionRefresh) {
            $refresh->drain();
        } else {
            $queue = new PostgresProjectionImplementation($fixture->connection)->createRefreshQueue(
                new UltraNormalizer(),
            );
            $worker = $refresh->worker();
            while (null !== ($delivery = $queue->reserve())) {
                $worker($delivery->envelope->message, MessageContext::empty());
                $queue->acknowledge($delivery);
            }
            self::assertEqualsCanonicalizing(
                [
                    ['family' => 'projection[' . $fixture->prefix . ']:orders', 'work_key' => '0-255'],
                    ['family' => 'projection[' . $fixture->prefix . ']:' . $nestedId, 'work_key' => '0-63'],
                    ['family' => 'projection[' . $fixture->prefix . ']:' . $nestedId, 'work_key' => '64-127'],
                    ['family' => 'projection[' . $fixture->prefix . ']:' . $nestedId, 'work_key' => '128-255'],
                ],
                $fixture->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work'),
            );
        }
        self::assertSame(['created'], $orders->names());
        self::assertSame(['created'], $nested->names());
    }

    public function test_a_default_postgres_family_dispatches_history_only_to_its_own_projection(): void
    {
        $fixture = $this->fixture('postgres');
        $orders = new OrdersProjection();
        $nested = new NestedOrdersProjection();
        $catalog = new ProjectionCatalog(
            new ProjectionRuntime($orders, new UltraNormalizer()),
            new ProjectionRuntime($nested, new UltraNormalizer()),
        );
        $postgres = new PostgresProjectionImplementation($fixture->connection);
        $queue = $postgres->createRefreshQueue(new UltraNormalizer());
        $refresh = $postgres->createRefresh($queue, $fixture->store, $catalog);
        $fixture->store->append([self::courseCreatedEvent('A', 'history')]);
        $refresh->activate('orders');
        self::assertSame(
            [['family' => 'projection:orders', 'work_key' => '0-255']],
            $fixture->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work'),
        );
        $delivery = $queue->reserve();
        self::assertNotNull($delivery);
        $refresh->worker()($delivery->envelope->message, MessageContext::empty());
        $queue->acknowledge($delivery);
        self::assertSame(['history'], $orders->names());
        self::assertSame([], $nested->names());
    }

    public function test_producer_signals_only_the_distinct_ranges_touched_by_an_append(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Asynchronous);
        $id = $f->runtime->projectionId();
        $f->refresh->split($id, 0, 255);
        $f->rebuilder->catchUp($f->runtime);
        $left = self::courseIdInBucketRange(0, 127);
        $right = self::courseIdInBucketRange(128, 255);
        $f->store->append([self::courseCreatedEvent($right, 'one'), self::courseCreatedEvent($right, 'two')]);
        $db = $f->fixture->connection;
        $pending = 'SELECT w.work_key FROM cache_refresh_request r JOIN cache_refresh_work w ON w.id = r.work ORDER BY w.work_key';
        self::assertSame(['128-255'], $db->fetchFirstColumn($pending));
        $f->store->append([self::courseCreatedEvent($left, 'three')]);
        self::assertSame(['0-127', '128-255'], $db->fetchFirstColumn($pending));
    }

    public function test_synchronous_projection_rejects_split(): void
    {
        $f = new ProjectionModeFixture($this->fixture('memory'), ProjectionMode::Synchronous);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Only asynchronous projections');
        $f->refresh->split($f->runtime->projectionId(), 0, 255);
    }

    public function test_uncommitted_routing_blocks_split_and_uncommitted_split_blocks_routing(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Asynchronous);
        $db = $f->fixture->connection;
        $peer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        $id = $f->runtime->projectionId();
        $f->refresh->activate($id);
        try {
            $peer->executeStatement('SET search_path TO ' . $db->fetchOne('SHOW search_path'));
            $peer->executeStatement("SET lock_timeout = '100ms'");
            $pg = new PostgresProjectionImplementation($peer, $f->fixture->prefix);
            $other = $pg->createRefresh(
                $pg->createRefreshQueue(new UltraNormalizer()),
                $f->fixture->store,
                $f->catalog,
            );
            $db->beginTransaction();
            $f->store->append([self::courseCreatedEvent('A', 'first')]);
            self::assertLockTimeout(fn() => $other->split($id, 0, 255));
            $db->commit();
            $db->beginTransaction();
            $f->refresh->split($id, 0, 255);
            self::assertLockTimeout(fn() => $other->activate($id));
            $db->rollBack();
            $other->split($id, 0, 255);
            $f->store->append([self::courseCreatedEvent('B', 'second')]);
            self::assertSame(2, $f->rebuilder->catchUp($f->runtime));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $peer->close();
        }
    }

    #[Group('slow')]
    #[Group('projection-concurrency')]
    public function test_append_waiting_for_a_split_routes_only_to_the_committed_child(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Asynchronous);
        $db = $f->fixture->connection;
        $id = $f->runtime->projectionId();
        $f->refresh->activate($id);
        $prefix = $f->fixture->prefix;
        $path = $db->fetchOne('SHOW search_path');
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $event = self::courseCreatedEvent(self::courseIdInBucketRange(128, 255), 'after split');
        $splitter = (int) $db->fetchOne('SELECT pg_backend_pid()');
        $worker = null;
        $db->beginTransaction();
        try {
            $f->refresh->split($id, 0, 255);
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $path, $prefix, $event): void {
                require_once __DIR__ . '/Support/Fixtures.php';
                require_once __DIR__ . '/Support/ProjectionModes.php';
                $writer = PostgresConnectionSupport::connection($dsn);
                try {
                    $writer->executeStatement("SELECT set_config('search_path', ?, false)", [$path]);
                    $events = PostgresTestSupport::storeForImplementation($writer, $prefix . 'event_', 'query-streams');
                    $pg = new PostgresProjectionImplementation($writer, $prefix);
                    $normalizer = new UltraNormalizer();
                    $runtime = new ProjectionRuntime(
                        new AsyncModeProjection($writer, $prefix . 'mode_model'),
                        $normalizer,
                    );
                    $refresh = $pg->createRefresh(
                        $pg->createRefreshQueue($normalizer),
                        $events,
                        new ProjectionCatalog($runtime),
                    );
                    checkpoint('ready', (int) $writer->fetchOne('SELECT pg_backend_pid()'));
                    new ProjectingEventStore($events, $refresh)->append([$event]);
                } finally {
                    $writer->close();
                }
            });
            $writer = $worker->awaitCheckpoint('ready')->payload;
            $worker->release('ready');
            $deadline = microtime(true) + 5.0;
            do {
                $blocked =
                    (int) $db->fetchOne('SELECT count(*) FROM unnest(pg_blocking_pids(?)) AS pid WHERE pid = ?', [
                        $writer,
                        $splitter,
                    ]);
                if ($blocked || null !== $worker->outcome()) {
                    break;
                }
                usleep(1_000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $blocked, 'Producer must wait for the uncommitted split.');
            $db->commit();
            $outcome = $worker->join();
            self::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            // Both children have their initial signal. Only the right child receives the append.
            self::assertSame(
                ['0-127', '128-255', '128-255'],
                $db->fetchFirstColumn(
                    'SELECT w.work_key FROM cache_refresh_request r JOIN cache_refresh_work w ON w.id = r.work ORDER BY w.work_key',
                ),
            );
            self::assertSame(1, $f->rebuilder->catchUp($f->runtime));
            self::assertSame(['after split'], $f->projection->names());
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($db);
        }
    }

    public function test_two_workers_commit_independent_segments_and_merge_waits_for_the_latest_cursors(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Asynchronous);
        $db = $f->fixture->connection;
        $peer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        $id = $f->runtime->projectionId();
        $left = self::courseIdInBucketRange(0, 127);
        $right = self::courseIdInBucketRange(128, 255);
        try {
            $peer->executeStatement('SET search_path TO ' . $db->fetchOne('SHOW search_path'));
            $peer->executeStatement("SET lock_timeout = '100ms'");
            $pg = new PostgresProjectionImplementation($db, $f->fixture->prefix);
            $queue = $pg->createRefreshQueue(new UltraNormalizer());
            $otherPg = new PostgresProjectionImplementation($peer, $f->fixture->prefix);
            $otherQueue = $otherPg->createRefreshQueue(new UltraNormalizer());
            $otherStore = PostgresTestSupport::storeForImplementation(
                $peer,
                $f->fixture->prefix . 'event_',
                'query-streams',
            );
            $runtime = new ProjectionRuntime(
                new AsyncModeProjection($peer, $f->projection->table),
                new UltraNormalizer(),
            );
            $other = $otherPg->createRefresh($otherQueue, $otherStore, new ProjectionCatalog($runtime));

            $f->store->append([self::courseCreatedEvent($left, 'left'), self::courseCreatedEvent($right, 'right')]);
            $retired = $queue->reserve();
            $f->refresh->split($id, 0, 255);
            $worker = $f->refresh->worker();
            $worker($retired->envelope->message, MessageContext::empty());
            $queue->acknowledge($retired);
            self::assertSame([], $f->projection->names());
            $first = $queue->reserve();
            $second = $otherQueue->reserve();
            self::assertNotNull($first);
            self::assertNotNull($second);
            $db->beginTransaction();
            $worker($first->envelope->message, MessageContext::empty());
            $other->worker()($second->envelope->message, MessageContext::empty());
            $otherQueue->acknowledge($second);
            self::assertCount(1, $peer->fetchFirstColumn('SELECT name FROM ' . $f->projection->table));
            self::assertLockTimeout(fn() => $other->merge($id, 0, 255));
            $db->commit();
            $other->merge($id, 0, 255);
            $worker($first->envelope->message, MessageContext::empty());
            $queue->acknowledge($first);
            self::assertSame(0, $f->rebuilder->catchUp($f->runtime, 1));
            self::assertEqualsCanonicalizing(['left', 'right'], $f->projection->names());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $peer->close();
        }
    }

    #[DataProvider('postgresStores')]
    public function test_merge_retains_a_late_commit_below_an_already_applied_sequence(string $backend): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Asynchronous);
        $db = $f->fixture->connection;
        $peer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        $id = $f->runtime->projectionId();
        $left = self::courseIdInBucketRange(0, 127);
        $right = self::courseIdInBucketRange(128, 191);
        $otherRight = self::courseIdInBucketRange(192, 255);
        try {
            $peer->executeStatement('SET search_path TO ' . $db->fetchOne('SHOW search_path'));
            $otherStore = PostgresTestSupport::storeForImplementation(
                $peer,
                $f->fixture->prefix . 'event_',
                'postgres' === $backend ? 'query-streams' : 'hstore',
            );
            $pg = new PostgresProjectionImplementation($peer, $f->fixture->prefix);
            $other = $pg->createRefresh($pg->createRefreshQueue(new UltraNormalizer()), $otherStore, $f->catalog);
            $f->refresh->split($id, 0, 255);
            $peer->beginTransaction();
            new ProjectingEventStore($otherStore, $other)->append([self::courseCreatedEvent($right, 'late')]);
            $f->store->append([self::courseCreatedEvent($otherRight, 'visible')]);
            self::assertSame(1, $f->rebuilder->catchUp($f->runtime, 1));
            $peer->commit();
            $f->refresh->merge($id, 0, 255);
            $f->store->append([self::courseCreatedEvent($left, 'other range')]);
            self::assertSame(2, $f->rebuilder->catchUp($f->runtime, 1));
            self::assertEqualsCanonicalizing(['late', 'visible', 'other range'], $f->projection->names());
        } finally {
            if ($peer->isTransactionActive()) {
                $peer->rollBack();
            }
            $peer->close();
        }
    }

    /** @return iterable<string,array{string}> */
    public static function postgresStores(): iterable
    {
        yield 'partition index' => ['postgres'];
        yield 'hstore' => ['hstore'];
    }

    private static function assertLockTimeout(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('The topology lock must wait for the other transaction.');
        } catch (DriverException $error) {
            self::assertSame('55P03', $error->getSQLState());
        }
    }
}

#[Projection(name: 'orders', partitionBy: 'courseId')]
final class OrdersProjection extends ModeProjection {}

#[Projection(name: 'orders:0-127_%', partitionBy: 'courseId')]
final class NestedOrdersProjection extends ModeProjection {}
