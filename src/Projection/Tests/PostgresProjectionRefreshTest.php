<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\CacheRefresh_Postgres\DrainRefreshCommand;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\Tests\Support\CourseProjection;
use Ultra\Projection\Tests\Support\CourseProjectionFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Transaction\TransactionManager;

require_once __DIR__ . '/Support/ProjectionFixtures.php';

final class PostgresProjectionRefreshTest extends ProjectionTestCase
{
    public static function stores(): iterable
    {
        yield 'partition index' => ['postgres'];
        yield 'hstore' => ['hstore'];
    }

    public function test_a_registered_projection_can_be_refreshed_from_the_console_without_a_queue(): void
    {
        $f = $this->fixture('postgres');
        $f->installRefreshStorage();
        $model = $f->durableProjection();
        $container = $this
            ->projectionUltraLight($f->store, new PostgresProjectionImplementation($f->connection, $f->prefix))
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($model)
            ->withAlias('test.drain', DrainRefreshCommand::class)
            ->boot();
        $family = ['family' => 'projection[' . $f->prefix . ']:durable_projection'];
        $f->store->append([self::courseCreatedEvent('A', 'Before')]);
        $container->projectionRefresh()->activate('durable_projection');
        $drain = new CommandTester($container->get('test.drain'));
        self::assertSame(0, $drain->execute($family));
        self::assertSame(['apply', 'flush'], array_column($model->rows(), 'action'));
        self::assertSame(0, $drain->execute($family));
        self::assertStringContainsString('0 refresh batches', $drain->getDisplay());
    }

    public function test_an_append_schedules_each_matching_projection_for_worker_execution(): void
    {
        $f = $this->fixture('postgres');
        $f->installRefreshStorage();
        $durable = $f->durableProjection();
        $model = new CourseProjection();
        $container = $this
            ->projectionUltraLight($f->store, new PostgresProjectionImplementation($f->connection, $f->prefix))
            ->withService($f->connection, Connection::class)
            ->withService($f->transactions, TransactionManager::class)
            ->withService($model)
            ->withService($durable)
            ->boot();
        $event = self::courseCreatedEvent('A', 'Shared', ['labels' => ['new']]);
        $container->eventStore()->append([$event]);
        self::assertSame([], $model->names());
        self::assertSame([], array_column($durable->rows(), 'action'));

        $worker = $container->get(RefreshWorker::class);
        self::assertSame(1, $worker->drain('projection[' . $f->prefix . ']:course_projection'));
        self::assertSame([], array_column($durable->rows(), 'action'));
        self::assertSame(['Shared'], $model->names());
        self::assertSame([$event->metadata], $model->receivedMetadata);
        self::assertEquals([$event->occurredAt], $model->occurrenceTimes);
        self::assertSame(1, $worker->drain());
        self::assertSame(['apply', 'flush'], array_column($durable->rows(), 'action'));
        self::assertSame(
            [
                ['family' => 'projection[' . $f->prefix . ']:course_projection', 'work_key' => '0-255'],
                ['family' => 'projection[' . $f->prefix . ']:durable_projection', 'work_key' => '0-255'],
            ],
            $f->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work ORDER BY family'),
        );
    }

    public function test_only_matching_partitioned_events_open_a_transaction_around_the_append(): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $fixture = $f->fixture;
        $inner = $this->createMock(EventStore::class);
        $transactions = [];
        $inner
            ->expects(self::exactly(3))
            ->method('append')
            ->willReturnCallback(static function (array $events) use ($fixture, &$transactions): void {
                $transactions[] = $fixture->connection->isTransactionActive();
                $fixture->store->append($events);
            });
        $store = new ProjectingEventStore($inner, $f->refresh);
        $store->append([new Event('unrelated', [], ['courseId' => 'c'])]);
        $store->append([new Event('runner.course.created', [], ['otherId' => 'x'])]);
        $store->append([self::courseCreatedEvent('c', 'recorded')]);

        static::assertSame([false, false, true], $transactions);
        static::assertCount(3, $fixture->store->load(StreamQuery::all())->events);
        static::assertSame(1, (int) $fixture->connection->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    #[TestWith([false], 'unmatched event')]
    #[TestWith([true], 'matching event')]
    public function test_an_append_conflict_rolls_back_the_source_transaction_and_any_scheduled_work(bool $matchesProjection): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $event = $matchesProjection
            ? self::courseCreatedEvent('c', 'conflicting')
            : new Event('unrelated', [], ['courseId' => 'c']);
        $query = StreamQuery::forStream(new DomainIdentifier('courseId', 'c'));
        $condition = $f->store->load($query)->appendCondition();
        $f->fixture->store->append([$event]);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->store->append([$event], $condition);
            static::fail('Expected optimistic conflict.');
        } catch (ConcurrencyException) {
            static::assertTrue($connection->isRollbackOnly());
        } finally {
            $connection->rollBack();
        }
        self::assertCount(1, $f->store->load($query)->events);
        self::assertFalse($f->worker()->processOne());
    }

    public function test_a_failed_invalidation_rolls_back_the_event(): void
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
        self::assertSame(1, $container->get(RefreshWorker::class)->drain());
        $f->connection->executeStatement('ALTER TABLE cache_refresh_request ADD CHECK (false)');

        try {
            $container->eventStore()->append([self::courseCreatedEvent('A', 'Rolled back')]);
            self::fail('Invalidation must fail.');
        } catch (DriverException $failure) {
            self::assertSame('23514', $failure->getSQLState());
        }

        self::assertSame([], $f->store->load(StreamQuery::all())->events);
        self::assertSame(0, (int) $f->connection->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    #[DataProvider('stores')]
    public function test_history_and_appends_resume_once_after_the_worker_restarts(string $backend): void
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
        $refresh = $pg->createRefresh($f->store, $catalog, batchSize: 1);
        $id = 'durable_projection';

        $f->store->append([self::courseCreatedEvent('A', 'First'), self::courseCreatedEvent('B', 'Second')]);
        $refresh->activate($id);
        $refresh->activate($id);
        self::assertTrue($refresh->worker()->processOne());
        self::assertSame(['apply', 'flush'], array_column($model->rows(), 'action'));
        $cursor = $db->fetchOne("SELECT convert_from(cursor,'UTF8') FROM cache_refresh_work");
        $remaining = $f->store->load(
            $catalog->definition($id)->streamQueryForSegment(0, 255),
            Checkpoint::deserialize($cursor),
        );
        self::assertSame(['Second'], array_column(array_column($remaining->events, 'payload'), 'name'));
        $container->eventStore()->append([self::courseCreatedEvent('C', 'Third')]);
        $db->beginTransaction();
        $container->eventStore()->append([self::courseCreatedEvent('D', 'Rolled back')]);
        $db->rollBack();
        $restarted = $pg->createRefresh($f->store, $catalog, batchSize: 1)->worker();
        $restarted->drain();
        self::assertSame(
            ['First', 'Second', 'Third'],
            array_column(array_filter($model->rows(), static fn(array $r): bool => 'apply' === $r['action']), 'name'),
        );
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    #[DataProvider('stores')]
    public function test_a_late_commit_behind_the_checkpoint_is_discovered_and_applied_once(string $backend): void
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
        $consumer = $container->get(RefreshWorker::class);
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
            $refresh = $producer->createRefresh($events, $container->projectionCatalog());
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
