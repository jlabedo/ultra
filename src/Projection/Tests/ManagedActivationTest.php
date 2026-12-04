<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\BucketHasher;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectionMode;
use Ultra\Projection\ProjectionPhase;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\ProjectionState;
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

    #[DataProvider('configurations')]
    public function test_history_tail_and_live_appends_are_each_applied_once(string $backend, bool $buffered): void
    {
        $f = new ProjectionModeFixture($this->fixture($backend), ProjectionMode::Synchronous, $buffered);
        $history = self::courseCreatedEvent('c', 'history', [
            'correlation_id' => 'cf32bb0c-bdcd-4a03-9681-4efc6d290c12',
        ]);
        $tail = self::courseCreatedEvent('c', 'tail', ['correlation_id' => '88ad5744-eec6-43a8-88c0-d7b0b9883c32']);
        $f->fixture->store->append([$history]);
        // Construction must not depend on arrival hints.
        static::assertSame(1, $f->rebuilder->catchUp($f->runtime, batchSize: 1));
        static::assertSame(ProjectionPhase::Building, $f->states->find('mode_projection')->phase);
        $f->store->append([$tail]);
        static::assertSame(['history'], $f->projection->names());
        static::assertSame(1, $f->rebuilder->activate($f->runtime, 1));
        static::assertSame(ProjectionPhase::Live, $f->states->find('mode_projection')->phase);
        $checkpoint = $f->fixture->segments->listSegments('mode_projection')[0]->checkpoint->serialize();
        $pending = new EventStoreUnitOfWork($f->store);
        $pending->append([self::courseCreatedEvent('c', 'live')]);
        $f->fixture->transactions->transactional($pending->flush(...));
        $pending->clear();
        static::assertSame(['history', 'tail', 'live'], $f->projection->names());
        static::assertSame(
            $checkpoint,
            $f->fixture->segments->listSegments('mode_projection')[0]->checkpoint->serialize(),
        );
        static::assertSame(0, $f->rebuilder->activate($f->runtime));
        static::assertSame(0, $f->rebuilder->catchUp($f->runtime));
        static::assertFalse($f->runner->backfillClaimedOnce(
            $f->runtime,
            'mode_projection',
            0,
            'old-worker',
        )->claimedSegment);
        static::assertSame(['history', 'tail', 'live'], $f->projection->names());
        static::assertSame([$history->metadata, $tail->metadata, []], $f->projection->receivedMetadata);
        static::assertSame(1, $f->projection->initialized);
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
        $f->runner->ensureInitialized($f->runtime);
        $one = $f->runner->runClaimedOnce($f->runtime, 'mode_projection', 0, 'worker', 1);
        static::assertFalse($one->caughtUp);
        static::assertSame(['one'], $f->projection->names());
        $two = $f->runner->runClaimedOnce($f->runtime, 'mode_projection', 0, 'worker', 1);
        static::assertTrue($two->caughtUp);
        static::assertSame(['one', 'two'], $f->projection->names());
        static::assertSame([$event->metadata, []], $f->projection->receivedMetadata);
        static::assertSame([], $f->states->all());
        static::assertSame([], $f->fixture->activity->affected());
    }

    public function test_failed_activation_rolls_back_the_tail_and_can_resume_without_duplicates(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->store->append([self::courseCreatedEvent('c', 'history')]);
        $f->rebuilder->catchUp($f->runtime);
        $before = $f->fixture->segments->listSegments('mode_projection')[0]->checkpoint->serialize();
        $f->store->append([self::courseCreatedEvent('c', 'tail')]);
        $f->projection->failAt = 'persistence';
        try {
            $f->rebuilder->activate($f->runtime);
            static::fail('Expected activation failure.');
        } catch (\RuntimeException $e) {
            static::assertSame('Failed persistence.', $e->getMessage());
        }
        static::assertSame(ProjectionPhase::Building, $f->states->find('mode_projection')->phase);
        static::assertSame(['history'], $f->projection->names());
        static::assertSame($before, $f->fixture->segments->listSegments('mode_projection')[0]->checkpoint->serialize());
        static::assertSame([], $f->projection->pending);
        $f->projection->failAt = null;
        static::assertSame(1, $f->rebuilder->activate($f->runtime));
        static::assertSame(['history', 'tail'], $f->projection->names());
    }

    public function test_reset_rebuilds_a_new_generation_and_stale_scheduling_claims_cannot_skip_history(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->store->append([self::courseCreatedEvent('c', 'one')]);
        $f->rebuilder->catchUp($f->runtime);
        $f->rebuilder->activate($f->runtime);
        $f->store->append([self::courseCreatedEvent('c', 'two')]);
        $f->runner->deleteProjection($f->runtime);
        static::assertSame(2, $f->states->find('mode_projection')->generation);
        static::assertSame(ProjectionPhase::Building, $f->states->find('mode_projection')->phase);
        static::assertSame([], $f->projection->names());
        $f->runner->backfillClaimedOnce($f->runtime, 'mode_projection', 0, 'old-queued-worker');
        $f->rebuilder->activate($f->runtime);
        static::assertSame(['one', 'two'], $f->projection->names());
    }

    public function test_activation_catches_up_all_split_segments_and_revokes_outstanding_claims(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->runner->ensureInitialized($f->runtime);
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
        $f->fixture->transactions->transactional(function () use ($f, $id): void {
            $f->states->lockExclusive($id);
            $f->states->save(new ProjectionState($id, 1, ProjectionPhase::Live, 'previous-definition'));
        });

        $f->store->append([new Event('unrelated', [], ['courseId' => 'c'])]);
        try {
            $f->store->append([self::courseCreatedEvent('c', 'incompatible')]);
            static::fail('Expected incompatible writer rejection.');
        } catch (\LogicException $e) {
            static::assertStringContainsString('incompatible managed projection', $e->getMessage());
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
        $coordinator = new \Ultra\Projection\Coordination\ProjectionCoordinator(
            $f->catalog,
            $f->runner,
            $f->fixture->activity,
            $f->fixture->leases,
            $f->fixture->activator,
        );
        $coordinator->run('coordinator');
        static::assertSame(['building', 'live'], $async->names());
        static::assertSame([], $f->fixture->activity->affected());
        static::assertSame(['building', 'live'], $f->projection->names());
    }

    public function test_buffered_reset_and_initialization_are_flushed_once_each(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $projection = new \Ultra\Projection\Tests\Support\BufferedLifecycleProjection(
            $f->fixture->connection,
            $f->projection->table,
        );
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $f->runner->ensureInitialized($runtime);
        static::assertSame(['initialize'], $projection->names());
        $f->runner->deleteProjection($runtime);
        static::assertSame(['initialize', 'reset', 'initialize'], $projection->names());
        static::assertSame([], $projection->pending);
    }

    public function test_buffered_initialization_failure_rolls_back_state_and_releases_its_buffer(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $projection = new \Ultra\Projection\Tests\Support\BufferedLifecycleProjection(
            $f->fixture->connection,
            $f->projection->table,
        );
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $projection->failAt = 'initialize';
        try {
            $f->runner->ensureInitialized($runtime);
            static::fail('Expected initializer failure.');
        } catch (\RuntimeException $e) {
            static::assertSame('Failed initialize.', $e->getMessage());
        }
        static::assertNull($f->states->find('mode_projection'));
        static::assertSame([], $projection->names());
        static::assertSame([], $projection->pending);
        $projection->failAt = null;
        $f->runner->ensureInitialized($runtime);
        static::assertSame(['initialize'], $projection->names());
    }
}
