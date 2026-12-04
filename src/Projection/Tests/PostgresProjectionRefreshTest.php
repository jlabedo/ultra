<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MessageContext;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\Tests\Support\ManagedModeProjection;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Transaction\TransactionManager;

require_once __DIR__ . '/Support/ProjectionModes.php';

final class PostgresProjectionRefreshTest extends ProjectionTestCase
{
    public static function stores(): iterable
    {
        yield 'partition index' => ['postgres'];
        yield 'hstore' => ['hstore'];
    }

    public function test_offline_projection_commands_catch_up_after_an_old_writer_commits(): void
    {
        $f = $this->fixture('postgres');
        $f->installRefreshStorage();
        $model = $f->durableProjection();
        $container = $this
            ->projectionUltraLight($f->store, new PostgresProjectionImplementation($f->connection, $f->prefix))
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($model)
            ->withAlias('test.backfill', 'ultra:cache-refresh:backfill')
            ->withAlias('test.activate', 'ultra:cache-refresh:activate')
            ->boot();
        $family = ['family' => 'projection[' . $f->prefix . ']:durable_projection'];
        $f->store->append([self::courseCreatedEvent('A', 'Before')]);
        self::assertSame(0, new CommandTester($container->get('test.backfill'))->execute($family));
        self::assertSame(['apply', 'flush'], array_column($model->rows(), 'action'));
        self::assertSame(0, $container->get(QueueWorker::class)->drain());
        $f->store->append([self::courseCreatedEvent('B', 'During deployment')]);
        self::assertSame(0, new CommandTester($container->get('test.activate'))->execute($family));
        self::assertSame(1, $container->get(QueueWorker::class)->drain());
        self::assertSame(['apply', 'flush', 'apply', 'flush'], array_column($model->rows(), 'action'));
    }

    public function test_a_mixed_append_applies_live_handlers_and_leaves_only_async_work_for_the_queue(): void
    {
        $f = $this->fixture('postgres');
        $f->installRefreshStorage();
        $async = $f->durableProjection();
        $sync = new ManagedModeProjection();
        $container = $this
            ->projectionUltraLight($f->store, new PostgresProjectionImplementation($f->connection, $f->prefix))
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($sync)
            ->withService($async)
            ->withAlias('test.rebuild', ProjectionRebuilder::class)
            ->boot();
        $container->get('test.rebuild')->activate($container->projectionCatalog()->runtime('mode_projection'));
        $container->eventStore()->append([self::courseCreatedEvent('A', 'Shared')]);
        self::assertSame(['Shared'], $sync->names());
        self::assertSame([], array_column($async->rows(), 'action'));

        self::assertSame(2, $container->get(QueueWorker::class)->drain());
        self::assertSame(['Shared'], $sync->names());
        self::assertSame(['apply', 'flush'], array_column($async->rows(), 'action'));
        self::assertSame(
            [
                ['family' => 'projection[' . $f->prefix . ']:durable_projection', 'work_key' => '0-255'],
                ['family' => 'projection[' . $f->prefix . ']:mode_projection', 'work_key' => '0-255'],
            ],
            $f->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work ORDER BY family'),
        );
    }

    public function test_a_failed_wake_rolls_back_the_event_and_its_invalidation(): void
    {
        $f = $this->fixture('postgres');
        $f->installRefreshStorage();
        $container = $this
            ->projectionUltraLight($f->store, new PostgresProjectionImplementation($f->connection, $f->prefix))
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($f->durableProjection())
            ->boot();
        $container->projectionRefresh()->activate('durable_projection');
        self::assertSame(1, $container->get(QueueWorker::class)->drain());
        $f->connection->executeStatement('ALTER TABLE async_queue_messages ADD CHECK (false)');

        try {
            $container->eventStore()->append([self::courseCreatedEvent('A', 'Rolled back')]);
            self::fail('Wake enqueue must fail.');
        } catch (DriverException $failure) {
            self::assertSame('23514', $failure->getSQLState());
        }

        self::assertSame([], $f->store->load(StreamQuery::all())->events);
        foreach (['cache_refresh_request', 'cache_refresh_wake', 'async_queue_messages'] as $table) {
            self::assertSame(0, (int) $f->connection->fetchOne('SELECT count(*) FROM ' . $table));
        }
    }

    #[DataProvider('stores')]
    public function test_history_and_appends_resume_once_through_the_queue(string $backend): void
    {
        $f = $this->fixture($backend);
        $f->installRefreshStorage();
        $db = $f->connection;
        $model = $f->durableProjection();
        $pg = new PostgresProjectionImplementation($db, $f->prefix);
        $container = $this
            ->projectionUltraLight($f->store, $pg)
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($model)
            ->boot();
        $catalog = $container->projectionCatalog();
        $queue = $pg->createRefreshQueue(new UltraNormalizer());
        $refresh = $pg->createRefresh($queue, $f->store, $catalog, batchSize: 1);
        $id = 'durable_projection';

        $f->store->append([self::courseCreatedEvent('A', 'First'), self::courseCreatedEvent('B', 'Second')]);
        $refresh->activate($id);
        $refresh->activate($id);
        $delivery = $queue->reserve();
        self::assertNotNull($delivery);
        $wake = $delivery->envelope->message;
        $worker = $refresh->worker(maxPagesPerWake: 1);
        $worker($wake, MessageContext::empty());
        self::assertSame(['apply', 'flush'], array_column($model->rows(), 'action'));
        $cursor = $db->fetchOne("SELECT convert_from(cursor,'UTF8') FROM cache_refresh_work");
        $remaining = $f->store->load(
            $catalog->definition($id)->streamQueryForSegment(0, 255),
            Checkpoint::deserialize($cursor),
        );
        self::assertSame(['Second'], array_column(array_column($remaining->events, 'payload'), 'name'));
        // Delivery replay after commit and before acknowledgement cannot apply the batch again.
        $worker($wake, MessageContext::empty());
        $queue->acknowledge($delivery);
        $container->eventStore()->append([self::courseCreatedEvent('C', 'Third')]);
        $db->beginTransaction();
        $container->eventStore()->append([self::courseCreatedEvent('D', 'Rolled back')]);
        $db->rollBack();
        $restarted = $pg->createRefresh($queue, $f->store, $catalog, batchSize: 1)->worker();
        while (null !== ($next = $queue->reserve())) {
            $restarted($next->envelope->message, MessageContext::empty());
            $queue->acknowledge($next);
        }
        self::assertSame(
            ['First', 'Second', 'Third'],
            array_column(array_filter($model->rows(), static fn(array $r): bool => 'apply' === $r['action']), 'name'),
        );
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    #[DataProvider('stores')]
    public function test_a_late_commit_behind_the_checkpoint_wakes_the_projection_and_is_applied_once(string $backend): void
    {
        $f = $this->fixture($backend);
        $f->installRefreshStorage();
        $model = $f->durableProjection();
        $pg = new PostgresProjectionImplementation($f->connection, $f->prefix);
        $container = $this
            ->projectionUltraLight($f->store, $pg)
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($model)
            ->boot();
        $id = 'durable_projection';
        $container->projectionRefresh()->activate($id);
        $consumer = $container->get(QueueWorker::class);
        self::assertSame(1, $consumer->drain());

        $peer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        try {
            $peer->executeStatement('SET search_path TO ' . $f->connection->fetchOne('SHOW search_path'));
            $peer->executeStatement("SET lock_timeout = '500ms'");
            $events = PostgresTestSupport::storeForImplementation(
                $peer,
                $f->prefix . 'event_',
                'hstore' === $backend ? 'hstore' : 'query-streams',
            );
            $producer = new PostgresProjectionImplementation($peer, $f->prefix);
            $refresh = $producer->createRefresh(
                $producer->createRefreshQueue(new UltraNormalizer()),
                $events,
                $container->projectionCatalog(),
            );
            $peer->beginTransaction();
            new \Ultra\Projection\ProjectingEventStore($events, $refresh)->append([self::courseCreatedEvent(
                'A',
                'Late',
            )]);

            $container->eventStore()->append([self::courseCreatedEvent('B', 'Visible')]);
            self::assertSame(1, $consumer->drain());
            self::assertSame(['Visible'], array_values(array_filter(array_column($model->rows(), 'name'))));
            $peer->commit();

            self::assertSame(1, $consumer->drain());
            self::assertSame(['Visible', 'Late'], array_values(array_filter(array_column($model->rows(), 'name'))));
            self::assertFalse($consumer->processOne());
        } finally {
            $peer->close();
        }
    }
}
