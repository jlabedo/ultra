<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\Event;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\TrackingProjection;

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class CheckpointProgressTest extends ProjectionTestCase
{
    #[DataProvider('backends')]
    public function test_backfill_advances_batched_checkpoints_without_activity_hints(string $backend): void
    {
        $projection = new TrackingProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $fixture = $this->fixture($backend);
        $eventStore = $fixture->store;
        $refresh = $fixture->refresh(new \Ultra\Projection\ProjectionCatalog($runtime));
        $eventStore->append([
            self::courseCreatedEvent('course-1', 'Math'),
            self::courseCreatedEvent('course-2', 'Science'),
        ]);

        static::assertSame(2, $refresh->rebuild($runtime, 1, false));
        static::assertSame(
            [
                'course-1' => 'Math',
                'course-2' => 'Science',
            ],
            $projection->names,
        );
    }

    #[DataProvider('backends')]
    public function test_registering_the_same_version_preserves_its_checkpoint(string $backend): void
    {
        $runtime = new ProjectionRuntime(new TrackingProjection(), new UltraNormalizer());
        $fixture = $this->fixture($backend);
        $refresh = $fixture->refresh(new \Ultra\Projection\ProjectionCatalog($runtime));
        $fixture->store->append([self::courseCreatedEvent('A', 'first')]);
        static::assertSame(1, $refresh->rebuild($runtime, 1, false));
        $refresh->activate($runtime->projectionId());
        static::assertSame(0, $refresh->rebuild($runtime, 1, false));
    }

    #[DataProvider('backends')]
    public function test_a_restarted_runner_applies_only_new_events_in_partition_order(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $projection = new TrackingProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $fixture->store->append([self::courseCreatedEvent('projection-resume-course', 'First')]);

        $catalog = new \Ultra\Projection\ProjectionCatalog($runtime);
        static::assertSame(1, $fixture->refresh($catalog)->rebuild($runtime, 1, false));
        $fixture->store->append([self::courseCreatedEvent('projection-resume-course', 'Second')]);
        static::assertSame(1, $fixture->refresh($catalog)->rebuild($runtime, 1, false));
        static::assertSame(['First', 'Second'], $projection->applied);
        static::assertSame(['projection-resume-course' => 'Second'], $projection->names);
        static::assertSame(2, $projection->flushes);
    }

    #[DataProvider('backends')]
    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_a_segment_applies_only_its_partition_range_and_handled_event_types(string $backend): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $fixture = $this->fixture($backend);
        $projection = new TrackingProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $left = self::courseIdInBucketRange(0, 127);
        $right = self::courseIdInBucketRange(128, 255);
        $fixture->store->append([
            self::courseCreatedEvent($right, 'Other partition'),
            new Event('unhandled.projection-event', [], ['courseId' => $left]),
            self::courseCreatedEvent($left, 'First'),
            self::courseCreatedEvent($left, 'Second'),
        ]);
        $fixture->runner->ensureInitialized($runtime);
        $fixture->runner->splitSegment($runtime, 0);

        $result = $fixture->runner->backfillClaimedOnce($runtime, 'tracking_projection', 0, 'left-worker');

        static::assertSame(2, $result->processedEvents);
        static::assertSame(['First', 'Second'], $projection->applied);
        static::assertSame([$left => 'Second'], $projection->names);
        static::assertSame(0, $fixture->segments->listSegments('tracking_projection')[1]->checkpoint->gapFloor->value);
    }
}
