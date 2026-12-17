<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\DurableProjection;
use Ultra\Projection\Tests\Support\ProjectionFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Projection_Postgres\PostgresProjectionRefresh;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

final class PartitionProjectionTest extends ProjectionTestCase
{
    public static function stores(): iterable
    {
        yield 'partition index' => ['postgres'];
        yield 'hstore' => ['hstore'];
    }

    #[DataProvider('stores')]
    public function test_a_synchronous_append_replays_only_its_partition_during_backfill(string $backend): void
    {
        $fixture = $this->fixture($backend);
        [$projection, $model, $refresh] = $this->register($fixture);
        $id = '1';
        $neighbor = '01';
        $fixture->store->append([
            self::courseCreatedEvent($neighbor, 'Neighbor'),
            self::courseCreatedEvent($id, 'History'),
        ]);

        $fixture->connection->beginTransaction();
        $projection->append([self::courseCreatedEvent($id, 'Current')]);
        self::assertSame(['History', 'Current'], self::applied($model));
        self::assertNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));
        self::assertSame([$id], $fixture->connection->fetchFirstColumn('SELECT tag FROM cache_refresh_tag_cursor'));
        $fixture->connection->commit();

        $worker = $refresh->worker();
        self::assertTrue($worker->processOne());
        self::assertSame(['History', 'Current', 'Neighbor'], self::applied($model));
        self::assertSame([2, 3, 1], $model->sequences);
        $projection->append([self::courseCreatedEvent($id, 'During backfill')]);
        $worker->drain();
        self::assertSame(['History', 'Current', 'Neighbor', 'During backfill'], self::applied($model));
        self::assertSame(0, (int) $fixture->connection->fetchOne('SELECT count(*) FROM cache_refresh_tag_cursor'));

        $projection->append([self::courseCreatedEvent($id, 'After consolidation')]);
        $worker->drain();
        self::assertSame(
            ['History', 'Current', 'Neighbor', 'During backfill', 'After consolidation'],
            self::applied($model),
        );
    }

    #[DataProvider('stores')]
    public function test_targeted_replay_batches_partitions_and_retires_each_cursor_separately(string $backend): void
    {
        $fixture = $this->fixture($backend);
        [$projection, $model, $refresh] = $this->register($fixture);
        $fixture->store->append([self::courseCreatedEvent('01', 'History')]);
        $projection->append([self::courseCreatedEvent('1', 'Already applied')]);
        $projection->append([
            self::courseCreatedEvent('01', 'Updated'),
            self::courseCreatedEvent('1', 'Latest'),
        ]);
        self::assertSame(['Already applied', 'History', 'Updated', 'Latest'], self::applied($model));
        self::assertSame([2, 1, 3, 4], $model->sequences);
        self::assertSame(
            ['apply', 'flush', 'apply', 'apply', 'apply', 'flush'],
            array_column($model->rows(), 'action'),
        );

        $worker = $refresh->worker();
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($worker->processOne());
        }
        self::assertSame(['1'], $fixture->connection->fetchFirstColumn('SELECT tag FROM cache_refresh_tag_cursor'));
        $worker->drain();
        self::assertSame([], $fixture->connection->fetchFirstColumn('SELECT tag FROM cache_refresh_tag_cursor'));
        self::assertCount(4, self::applied($model));
    }

    #[DataProvider('stores')]
    public function test_distant_local_cursors_share_a_flush_without_replaying_covered_history(string $backend): void
    {
        $fixture = $this->fixture($backend);
        [$projection, $model] = $this->register($fixture);
        $fixture->store->append([
            self::courseCreatedEvent('A', 'Earlier'),
            self::courseCreatedEvent('B', 'Covered'),
            ...array_fill(0, 40, self::courseCreatedEvent('C', 'Unrequested')),
            self::courseCreatedEvent('A', 'Between'),
            self::courseCreatedEvent('B', 'Latest stable'),
        ]);
        $projection->append([self::courseCreatedEvent('B', 'First append')]);
        $projection->append([self::courseCreatedEvent('A', 'New A'), self::courseCreatedEvent('B', 'New B')]);
        self::assertSame(2, count(array_keys(array_column($model->rows(), 'action'), 'flush', true)));
        self::assertSame(
            ['Covered', 'Latest stable', 'First append', 'Earlier', 'Between', 'New A', 'New B'],
            self::applied($model),
        );
    }

    public function test_a_failed_synchronous_refresh_rolls_back_the_source_and_can_be_retried(): void
    {
        $fixture = $this->fixture('postgres');
        [$projection, $model, $refresh] = $this->register($fixture);
        $fixture->store->append([self::courseCreatedEvent('A', 'History')]);
        $event = self::courseCreatedEvent('A', 'Retry');
        $model->failAt = 'flush';
        try {
            $projection->append([$event]);
            self::fail('Expected the projection flush to fail.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Failed flush.', $failure->getMessage());
        }

        self::assertCount(1, $fixture->store->load(StreamQuery::all())->events);
        self::assertSame([], $model->rows());
        self::assertSame(0, (int) $fixture->connection->fetchOne('SELECT count(*) FROM cache_refresh_tag_cursor'));
        self::assertSame(0, (int) $fixture->connection->fetchOne('SELECT count(tag) FROM cache_refresh_request'));

        $model->failAt = null;
        $projection->append([$event]);
        $refresh->worker()->drain();
        self::assertSame(['History', 'Retry'], self::applied($model));
    }

    public function test_a_synchronous_projection_updates_its_read_model_in_the_buffered_postgres_transaction(): void
    {
        $fixture = $this->fixture('postgres');
        $model = $fixture->durableProjection(synchronous: true);
        $container = $this
            ->projectionUltraLight($fixture->store, new PostgresProjectionImplementation($fixture->connection))
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->connection, Connection::class)
            ->withService($fixture->transactions, TransactionManager::class)
            ->withService($model)
            ->withClass(LateProjectionSource::class)
            ->withAlias('test.late', LateProjectionSource::class)
            ->withAlias('test.cache', CacheRefresh::class)
            ->withAlias('test.direct', EventStoreUnitOfWork::class . '.inner')
            ->withAlias('test.runner', UnitOfWork::class)
            ->boot();
        $runner = $container->get('test.runner');
        $fixture->store->append([self::courseCreatedEvent('A', 'History')]);

        $source = $container->get('test.late');
        $source->write = static function () use ($fixture, $model): void {
            self::assertCount(2, $fixture->store->load(StreamQuery::all())->events);
            self::assertSame([], self::applied($model));
        };
        $fixture->transactions->transactional(function () use ($runner, $container, $model, $fixture): void {
            $runner->run(function () use ($container, $model): void {
                $container->eventStore()->append([self::courseCreatedEvent('A', 'Buffered')]);
                self::assertSame([], self::applied($model));
            });
            self::assertSame(['History', 'Buffered'], self::applied($model));
            self::assertNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));
        });
        self::assertSame(['History', 'Buffered'], self::applied($model));
        self::assertTrue($source->flushed);

        // A direct append isolates the caller’s pending work. Workers require a clean scope.
        $cache = $container->get('test.cache');
        $cache->activate('other', 'other', 'key', schedule: false);
        $queue = $cache->pending();
        $runner->run(function () use ($queue, $container, $model, $fixture): void {
            $queue->enqueue('other', ['x']);
            $container->get('test.direct')->append([self::courseCreatedEvent('A', 'Direct')]);
            self::assertSame(['History', 'Buffered', 'Direct'], self::applied($model));
            try {
                $container->projectionRefresh()->worker()->drain();
                self::fail('A worker must not consume application buffers.');
            } catch (\LogicException $exception) {
                self::assertSame('Drain cache refreshes outside application work.', $exception->getMessage());
            }
            self::assertTrue($queue->hasPendingChanges());
            self::assertSame(0, (int) $fixture->connection->fetchOne('SELECT count(tag) FROM cache_refresh_request'));
        });
        $container->projectionRefresh()->worker()->drain();
        self::assertFalse($queue->hasPendingChanges());
        self::assertSame(['x'], $fixture->connection->fetchFirstColumn('SELECT tag FROM cache_refresh_request'));
    }

    public function test_a_worker_page_applies_uncovered_partitions_in_a_single_batch(): void
    {
        $fixture = $this->fixture('postgres');
        [$projection, $model, $refresh] = $this->register($fixture, batchSize: 10);
        $fixture->store->append([
            self::courseCreatedEvent('B', 'First uncovered event'),
            self::courseCreatedEvent('A', 'History'),
            self::courseCreatedEvent('C', 'Second uncovered event'),
        ]);
        $projection->append([self::courseCreatedEvent('A', 'Current')]);

        self::assertTrue($refresh->worker()->processOne());
        self::assertSame(
            ['History', 'Current', 'First uncovered event', 'Second uncovered event'],
            self::applied($model),
        );
        self::assertSame(
            ['apply', 'apply', 'flush', 'apply', 'apply', 'flush'],
            array_column($model->rows(), 'action'),
        );
    }

    #[DataProvider('stores')]
    public function test_repeated_targeted_appends_share_one_checkpoint_during_a_rebuild(string $backend): void
    {
        $fixture = $this->fixture($backend);
        [$projection, $model, $refresh] = $this->register($fixture);
        $left = 'left';
        $right = 'right';
        $fixture->store->append([
            self::courseCreatedEvent($right, 'Right history'),
            self::courseCreatedEvent($left, 'Left history'),
        ]);
        $projection->append([self::courseCreatedEvent($left, 'First')]);
        $projection->append([self::courseCreatedEvent($left, 'Second')]);
        self::assertSame(['Left history', 'First', 'Second'], self::applied($model));

        $refresh->worker()->drain();
        self::assertSame(['Left history', 'First', 'Second', 'Right history'], self::applied($model));
        self::assertSame(0, (int) $fixture->connection->fetchOne('SELECT count(*) FROM cache_refresh_tag_cursor'));
    }

    public function test_an_asynchronous_tag_satisfies_the_receipt_ahead_of_the_backfill(): void
    {
        $fixture = $this->fixture('postgres');
        [$projection, $model, $refresh] = $this->register($fixture, synchronous: false);
        $fixture->store->append([
            self::courseCreatedEvent('B', 'First backfill page'),
            self::courseCreatedEvent('C', 'Remaining backfill'),
            self::courseCreatedEvent('A', 'History'),
        ]);
        $tracking = $refresh->tracking();
        $capture = $tracking->capture(fn() => $projection->append([self::courseCreatedEvent(
            'A',
            'Current',
        )]), expect: ['durable_projection']);
        self::assertNotNull($capture->receipt);
        self::assertSame([], self::applied($model));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, timeoutMilliseconds: 0));

        $worker = $refresh->worker();
        self::assertTrue($worker->processOne());
        self::assertSame(['First backfill page'], self::applied($model));
        self::assertTrue($worker->processOne());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, timeoutMilliseconds: 0));
        self::assertSame(['First backfill page', 'History', 'Current'], self::applied($model));

        $worker->drain();
        self::assertSame(['First backfill page', 'History', 'Current', 'Remaining backfill'], self::applied($model));
    }

    public function test_the_worker_revisits_a_gap_after_a_partition_commits_late(): void
    {
        $fixture = $this->fixture('postgres');
        [$projection, $model, $refresh, $normalizer] = $this->register($fixture, synchronous: false);
        $worker = $refresh->worker();
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $peer = PostgresConnectionSupport::connection($dsn);
        try {
            $peer->executeStatement('SET search_path TO ' . $fixture->connection->fetchOne('SHOW search_path'));
            $fixture->connection->executeStatement("SET lock_timeout = '500ms'");
            $events = PostgresTestSupport::storeForImplementation($peer, $fixture->prefix . 'event_', 'query-streams');
            $runtime = new ProjectionRuntime(new DurableProjection($peer, $model->table), $normalizer);
            $late = new ProjectingEventStore($events, new PostgresProjectionImplementation($peer)->createRefresh(
                $events,
                new ProjectionCatalog($runtime),
                1,
            ));
            $peer->beginTransaction();
            $late->append([self::courseCreatedEvent('A', 'Late'), self::courseCreatedEvent('D', 'Also late')]);
            $projection->append([
                self::courseCreatedEvent('B', 'Visible'),
                self::courseCreatedEvent('C', 'Also visible'),
            ]);
            $worker->drain();
            self::assertSame(['Visible', 'Also visible'], self::applied($model));
            self::assertNotNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));

            $peer->commit();
            $worker->drain();
            self::assertSame(['Visible', 'Also visible', 'Late', 'Also late'], self::applied($model));
            self::assertFalse($worker->processOne());
        } finally {
            $peer->close();
            $fixture->connection->executeStatement('RESET lock_timeout');
        }
    }

    /** @return array{ProjectingEventStore, DurableProjection, PostgresProjectionRefresh, UltraNormalizer} */
    private function register(ProjectionFixture $fixture, bool $synchronous = true, int $batchSize = 1): array
    {
        $model = $fixture->durableProjection($synchronous);
        $normalizer = $this->projectionUltraLight()->boot()->normalizer();
        $runtime = new ProjectionRuntime($model, $normalizer);
        $refresh = new PostgresProjectionImplementation($fixture->connection)->createRefresh(
            $fixture->store,
            new ProjectionCatalog($runtime),
            $batchSize,
        );
        $refresh->activate($runtime->projectionId());
        return [new ProjectingEventStore($fixture->store, $refresh), $model, $refresh, $normalizer];
    }

    /** @return list<string> */
    private static function applied(DurableProjection $model): array
    {
        return array_values(array_column(
            array_filter($model->rows(), static fn(array $row): bool => 'apply' === $row['action']),
            'name',
        ));
    }
}

#[AsTaggedItem(priority: -10000)]
final class LateProjectionSource implements UnitOfWorkParticipant
{
    public ?\Closure $write = null;
    public bool $flushed = false;

    public function hasPendingChanges(): bool
    {
        return null !== $this->write;
    }

    public function flush(): void
    {
        if (null !== $this->write) {
            ($this->write)();
            $this->flushed = true;
            $this->clear();
        }
    }

    public function clear(): void
    {
        $this->write = null;
    }
}
