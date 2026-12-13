<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\InMemory\InMemoryProjectionRefresh;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\CourseProjectionBase;
use Ultra\Projection\Tests\Support\CourseProjectionFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\SynchronousBufferedCourseProjection;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\UnitOfWork\UnitOfWork;

require_once __DIR__ . '/Support/ProjectionFixtures.php';

final class ProjectionWorkTest extends ProjectionTestCase
{
    #[DataProvider('backends')]
    public function test_projection_names_sharing_a_prefix_have_independent_works(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $orders = new OrdersProjection();
        $nested = new NestedOrdersProjection();
        $nestedId = 'orders:archive_%';
        $catalog = new ProjectionCatalog(
            new ProjectionRuntime($orders, new UltraNormalizer()),
            new ProjectionRuntime($nested, new UltraNormalizer()),
        );
        $refresh = $fixture->refresh($catalog);
        new ProjectingEventStore($fixture->store, $refresh)->append([self::courseCreatedEvent('A', 'created')]);
        if ($refresh instanceof InMemoryProjectionRefresh) {
            $refresh->drain();
        } else {
            $refresh->worker()->drain();
            self::assertEqualsCanonicalizing(
                [
                    ['family' => 'orders', 'work_key' => '[]'],
                    ['family' => $nestedId, 'work_key' => '[]'],
                ],
                $fixture->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work'),
            );
        }
        self::assertSame(['created'], $orders->names());
        self::assertSame(['created'], $nested->names());
    }

    #[DataProvider('backends')]
    public function test_grouped_replay_keeps_each_partition_current_across_pages(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $model = new SynchronousBufferedCourseProjection();
        $unit = new UnitOfWork($model, $fixture->transactions);
        $refresh = $fixture->refresh(new ProjectionCatalog(
            new ProjectionRuntime($model, new UltraNormalizer(), unitOfWork: $unit),
        ));
        $store = new ProjectingEventStore($fixture->store, $refresh);
        $history = [];
        for ($i = 1; $i <= 1001; ++$i) {
            $history[] = self::courseCreatedEvent(0 === ($i % 2) ? '1' : '01', (string) $i);
        }
        $fixture->store->append($history);
        $store->append([self::courseCreatedEvent('1', 'A'), self::courseCreatedEvent('01', 'B')]);
        $store->append([self::courseCreatedEvent('1', 'C'), self::courseCreatedEvent('01', 'D')]);
        self::assertSame([...array_map(strval(...), range(1, 1001)), 'A', 'B', 'C', 'D'], $model->names());
    }

    #[DataProvider('backends')]
    public function test_default_traversal_commits_1024_events_then_resumes_at_the_next_event(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $orders = new OrdersProjection();
        $catalog = new ProjectionCatalog(new ProjectionRuntime($orders, new UltraNormalizer()));
        $refresh = null === $fixture->connection
            ? $fixture->refresh($catalog)
            : new PostgresProjectionImplementation($fixture->connection)->createRefresh($fixture->store, $catalog);
        $worker = $refresh instanceof InMemoryProjectionRefresh ? $refresh : $refresh->worker();
        $history = [];
        for ($i = 1; $i <= 1025; ++$i) {
            $history[] = self::courseCreatedEvent('A', (string) $i);
        }
        $fixture->store->append($history);
        $refresh->activate('orders');

        self::assertTrue($worker->processOne());
        self::assertSame(array_map(strval(...), range(1, 1024)), $orders->names());
        self::assertSame(1, $worker->drain());
        self::assertSame(array_map(strval(...), range(1, 1025)), $orders->names());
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
        $refresh = $postgres->createRefresh($fixture->store, $catalog);
        $fixture->store->append([self::courseCreatedEvent('A', 'history')]);
        $refresh->activate('orders');
        self::assertSame(
            [['family' => 'orders', 'work_key' => '[]']],
            $fixture->connection->fetchAllAssociative('SELECT family, work_key FROM cache_refresh_work'),
        );
        self::assertTrue($refresh->worker()->processOne());
        self::assertSame(['history'], $orders->names());
        self::assertSame([], $nested->names());
    }

    public function test_one_work_receives_distinct_partition_tags_and_preserves_every_event(): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $f->store->append([
            self::courseCreatedEvent('1', 'one'),
            self::courseCreatedEvent('1', 'two'),
            self::courseCreatedEvent('01', 'three'),
        ]);
        $db = $f->fixture->connection;
        self::assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_work'));
        self::assertSame(
            ['01', '1'],
            $db->fetchFirstColumn('SELECT tag FROM cache_refresh_request WHERE tag IS NOT NULL ORDER BY tag'),
        );
        $f->worker()->drain();
        self::assertEqualsCanonicalizing(['one', 'two', 'three'], $f->projection->names());
    }

    public function test_registration_preserves_existing_progress_and_a_pending_receipt(): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $id = $f->runtime->projectionId();
        $f->store->append([self::courseCreatedEvent('A', 'before')]);
        $f->worker()->drain();
        $db = $f->fixture->connection;
        $tracking = $f->refresh->tracking();
        $capture = $tracking->capture(fn() => $f->store->append([self::courseCreatedEvent(
            'B',
            'after',
        )]), expect: [$id]);
        self::assertNotNull($capture->receipt);
        $f->refresh->activate($id);
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 0));
        $f->worker()->drain();
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 0));
        self::assertSame(['before', 'after'], $f->projection->names());
        self::assertSame(['[]'], $db->fetchFirstColumn('SELECT work_key FROM cache_refresh_work'));
    }
}

#[Projection(name: 'orders', partitionBy: 'courseId')]
final class OrdersProjection extends CourseProjectionBase {}

#[Projection(name: 'orders:archive_%', partitionBy: 'courseId')]
final class NestedOrdersProjection extends CourseProjectionBase {}
