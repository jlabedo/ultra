<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectionMode;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\ProjectionModeFixture;
use Ultra\Projection\Tests\Support\ProjectionTestCase;

require_once __DIR__ . '/Support/ProjectionModes.php';

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class ManagedActivationTest extends ProjectionTestCase
{
    public static function configurations(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach ([false, true] as $buffered) {
                yield "$backend/buffer=$buffered" => [$backend, $buffered];
            }
        }
    }

    #[DataProvider('backends')]
    public function test_a_new_version_has_its_own_cursor_and_cutover_while_the_old_version_stays_live(string $backend): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Synchronous);
        $f->rebuilder->activate($f->runtime);
        $f->store->append([self::courseCreatedEvent('A', 'history')]);

        $table = $f->fixture->prefix . 'model_v2';
        $db = $f->fixture->connection;
        if (null !== $db) {
            $f->fixture->registerReadModel($table);
            $db->executeStatement('CREATE TABLE ' . $table . ' (position bigserial, course_id text, name text)');
        }
        $model = new \Ultra\Projection\Tests\Support\VersionTwoProjection($db, $table);
        $v2 = new ProjectionRuntime($model, new UltraNormalizer());
        $f->catalog->add($v2);
        $f->refresh->activate($v2->projectionId());
        $f->store->append([self::courseCreatedEvent('A', 'during replay')]);
        self::assertSame(['history', 'during replay'], $f->projection->names());
        self::assertSame([], $model->names());
        self::assertSame(2, $f->rebuilder->activate($v2, batchSize: 1));
        $f->store->append([self::courseCreatedEvent('A', 'live')]);
        self::assertSame(['history', 'during replay', 'live'], $model->names());
        self::assertSame($model->names(), $f->projection->names());
    }

    #[DataProvider('configurations')]
    public function test_history_tail_and_live_appends_are_each_applied_once(string $backend, bool $buffered): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Synchronous, $buffered);
        $history = self::courseCreatedEvent('c', 'history', ['correlation_id' => 'history-trace']);
        $tail = self::courseCreatedEvent('c', 'tail', ['correlation_id' => 'tail-trace']);
        $f->fixture->store->append([$history]);
        // Construction must not depend on arrival hints.
        static::assertSame(1, $f->rebuilder->catchUp($f->runtime, batchSize: 1));
        static::assertSame('building', $f->refresh->phase('mode_projection'));
        $f->store->append([$tail]);
        static::assertSame(['history'], $f->projection->names());
        static::assertSame(1, $f->rebuilder->activate($f->runtime, 1));
        static::assertSame('live', $f->refresh->phase('mode_projection'));
        $pending = new EventStoreUnitOfWork($f->store);
        $pending->append([self::courseCreatedEvent('c', 'live')]);
        $f->fixture->transactions->transactional($pending->flush(...));
        $pending->clear();
        static::assertSame(['history', 'tail', 'live'], $f->projection->names());
        static::assertSame(0, $f->rebuilder->activate($f->runtime));
        static::assertSame(0, $f->rebuilder->catchUp($f->runtime));
        static::assertSame(['history', 'tail', 'live'], $f->projection->names());
        static::assertSame([$history->metadata, $tail->metadata, []], $f->projection->receivedMetadata);
    }

    #[DataProvider('configurations')]
    public function test_async_batches_use_the_same_private_persistence_without_inline_execution(
        string $backend,
        bool $buffered,
    ): void {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Asynchronous, $buffered);
        $event = self::courseCreatedEvent('c', 'one', ['labels' => ['created', null, 'course']]);
        $f->store->append([$event, self::courseCreatedEvent('c', 'two')]);
        static::assertSame([], $f->projection->names());
        $f->refresh->activate($f->runtime->projectionId());
        static::assertSame(2, $f->rebuilder->catchUp($f->runtime, batchSize: 1));
        static::assertSame(['one', 'two'], $f->projection->names());
        static::assertSame([$event->metadata, []], $f->projection->receivedMetadata);
    }

    public function test_failed_activation_rolls_back_the_tail_and_can_resume_without_duplicates(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->store->append([self::courseCreatedEvent('c', 'history')]);
        $f->rebuilder->catchUp($f->runtime);
        $before = $f->fixture->connection->fetchOne("SELECT encode(cursor,'hex') FROM cache_refresh_work");
        $f->store->append([self::courseCreatedEvent('c', 'tail')]);
        $f->projection->failAt = 'persistence';
        try {
            $f->rebuilder->activate($f->runtime);
            static::fail('Expected activation failure.');
        } catch (\RuntimeException $e) {
            static::assertSame('Failed persistence.', $e->getMessage());
        }
        static::assertSame('building', $f->refresh->phase('mode_projection'));
        static::assertSame(['history'], $f->projection->names());
        static::assertSame(
            $before,
            $f->fixture->connection->fetchOne("SELECT encode(cursor,'hex') FROM cache_refresh_work"),
        );
        static::assertSame([], $f->projection->pending);
        $f->projection->failAt = null;
        static::assertSame(1, $f->rebuilder->activate($f->runtime));
        static::assertSame(['history', 'tail'], $f->projection->names());
    }

    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_activation_catches_up_all_split_segments_and_revokes_outstanding_claims(): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->refresh->activate($f->runtime->projectionId());
        $f->runner->splitSegment($f->runtime, 0);
        $left = self::courseIdInBucketRange(0, 127);
        $right = self::courseIdInBucketRange(128, 255);
        $f->store->append([self::courseCreatedEvent($left, 'left'), self::courseCreatedEvent($right, 'right')]);
        $f->runner->claimSegment($f->runtime, 0, 'queued');
        static::assertSame(2, $f->rebuilder->activate($f->runtime, 1));
        static::assertSame(['left', 'right'], $f->projection->names());
        foreach ($f->fixture->segments->listSegments('mode_projection') as $segment) {
            static::assertNull($segment->workerId);
        }
        static::assertFalse($f->runner->runClaimedOnce($f->runtime, 'mode_projection', 0, 'queued')->claimedSegment);
    }

    public function test_writer_checks_a_stored_fingerprint_only_when_its_projection_handles_the_event(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous);
        $id = $f->runtime->projectionId();
        $f->rebuilder->activate($f->runtime);
        $f->fixture->connection->executeStatement("UPDATE cache_refresh_work SET signature = 'previous-definition'");
        $f->store->append([new Event('unrelated', [], ['courseId' => 'c'])]);
        try {
            $f->store->append([self::courseCreatedEvent('c', 'incompatible')]);
            static::fail('Expected incompatible writer rejection.');
        } catch (\LogicException $e) {
            static::assertStringContainsString('incompatible refresh definition', $e->getMessage());
        }
        $events = $f->fixture->store->load(StreamQuery::all())->events;
        static::assertCount(1, $events);
        static::assertSame('unrelated', $events[0]->eventType);
        static::assertSame([], $f->projection->names());
    }

    public function test_one_append_routes_mixed_modes_and_the_coordinator_discards_obsolete_live_activity(): void
    {
        $f = new ProjectionModeFixture($this->fixture('memory'), ProjectionMode::Synchronous, true);
        $async = new \Ultra\Projection\Tests\Support\AdditionalAsyncModeProjection();
        $f->catalog->add(new ProjectionRuntime($async, new UltraNormalizer()));
        $f->store->append([self::courseCreatedEvent('c', 'building')]);
        static::assertSame([], $async->names());
        static::assertSame([], $f->projection->names());
        $f->rebuilder->activate($f->runtime);
        $f->store->append([self::courseCreatedEvent('c', 'live')]);
        static::assertSame(['building', 'live'], $f->projection->names());
        static::assertSame([], $async->names());
        $f->refresh->drain();
        static::assertSame(['building', 'live'], $async->names());
        static::assertSame(['building', 'live'], $f->projection->names());
    }
}
