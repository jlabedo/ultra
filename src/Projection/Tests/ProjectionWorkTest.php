<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\InMemory\InMemoryProjectionRefresh;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\CourseProjectionBase;
use Ultra\Projection\Tests\Support\CourseProjectionFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;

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
                    ['family' => 'orders', 'work_key' => 'all'],
                    ['family' => $nestedId, 'work_key' => 'all'],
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
        $refresh = $postgres->createRefresh($fixture->store, $catalog);
        $fixture->store->append([self::courseCreatedEvent('A', 'history')]);
        $refresh->activate('orders');
        self::assertSame(
            [['family' => 'orders', 'work_key' => 'all']],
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

    public function test_an_existing_full_range_work_keeps_its_progress_and_pending_receipt(): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $id = $f->runtime->projectionId();
        $f->store->append([self::courseCreatedEvent('A', 'before')]);
        $f->worker()->drain();
        $db = $f->fixture->connection;
        $db->executeStatement("UPDATE cache_refresh_work SET work_key = '0-255'");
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
        self::assertSame(['0-255'], $db->fetchFirstColumn('SELECT work_key FROM cache_refresh_work'));
    }

    #[DataProvider('legacyLayouts')]
    public function test_incompatible_progress_rejects_an_append_before_writing(string $key, ?string $cursor): void
    {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $db = $f->fixture->connection;
        self::installLegacyWork($f, $key, $cursor);
        try {
            $f->store->append([self::courseCreatedEvent('A', 'must roll back')]);
            self::fail('Incompatible progress requires a rebuild.');
        } catch (\LogicException $failure) {
            self::assertStringContainsString('Rebuild', $failure->getMessage());
        }
        self::assertSame([], $f->fixture->store->load(StreamQuery::all())->events);
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_request'));
    }

    #[DataProvider('legacyLayouts')]
    public function test_worker_defers_incompatible_progress_without_consuming_history(
        string $key,
        ?string $cursor,
    ): void {
        $f = new CourseProjectionFixture($this->fixture('postgres'));
        $db = $f->fixture->connection;
        $f->fixture->store->append([self::courseCreatedEvent('A', 'history')]);
        self::installLegacyWork($f, $key, $cursor);
        $db->executeStatement("INSERT INTO cache_refresh_request (work) VALUES ('legacy')");

        self::assertTrue($f->worker()->processOne());
        self::assertSame([], $f->projection->names());
        self::assertSame(1, (int) $db->fetchOne('SELECT failures FROM cache_refresh_request'));
        self::assertStringContainsString('Rebuild', $db->fetchOne('SELECT last_error FROM cache_refresh_request'));
        self::assertSame($cursor, $db->fetchOne("SELECT convert_from(cursor, 'UTF8') FROM cache_refresh_work"));
    }

    private static function installLegacyWork(CourseProjectionFixture $f, string $key, ?string $cursor): void
    {
        $f->fixture->connection->executeStatement("INSERT INTO cache_refresh_work (id, family, work_key, cursor) VALUES (?, ?, ?, convert_to(?, 'UTF8'))", [
            'legacy',
            $f->runtime->projectionId(),
            $key,
            $cursor,
        ]);
    }

    public static function legacyLayouts(): iterable
    {
        yield 'split' => ['0-127', null];
        yield 'merged with different checkpoints' => [
            '0-255',
            json_encode([
                [0, 127, null],
                [128, 255, Checkpoint::beginning()->serialize()],
            ], JSON_THROW_ON_ERROR),
        ];
    }
}

#[Projection(name: 'orders', partitionBy: 'courseId')]
final class OrdersProjection extends CourseProjectionBase {}

#[Projection(name: 'orders:archive_%', partitionBy: 'courseId')]
final class NestedOrdersProjection extends CourseProjectionBase {}
