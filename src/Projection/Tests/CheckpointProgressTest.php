<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\InMemory\InMemoryProjectionRefresh;
use Ultra\Projection\ProjectingEventStore;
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
            new Event('unrelated', [], ['courseId' => 'course-2']),
            // PostgreSQL uses single-event pages here. Traversal must continue past an unroutable page.
            new Event('runner.course.created', [], ['otherId' => 'legacy']),
            self::courseCreatedEvent('course-2', 'Science', ['sequence' => 999]),
        ]);

        $refresh->activate($runtime->projectionId());
        $worker = $refresh instanceof InMemoryProjectionRefresh ? $refresh : $refresh->worker();
        static::assertGreaterThan(0, $worker->drain());
        $sequences = $eventStore->load(StreamQuery::all())->sequences;
        static::assertSame([$sequences[0], $sequences[3]], array_column($projection->records, 'sequence'));
        static::assertSame(['sequence' => 999], $projection->records[1]->envelope->metadata);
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
        $refresh->activate($runtime->projectionId());
        $worker = $refresh instanceof InMemoryProjectionRefresh ? $refresh : $refresh->worker();
        static::assertGreaterThan(0, $worker->drain());
        $refresh->activate($runtime->projectionId());
        static::assertSame(0, $worker->drain());
    }

    #[DataProvider('backends')]
    public function test_a_restarted_runner_applies_only_new_events_in_partition_order(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $projection = new TrackingProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $catalog = new \Ultra\Projection\ProjectionCatalog($runtime);
        $refresh = $fixture->refresh($catalog);
        $source = new ProjectingEventStore($fixture->store, $refresh);
        $source->append([self::courseCreatedEvent('projection-resume-course', 'First')]);
        $worker = $refresh instanceof InMemoryProjectionRefresh ? $refresh : $refresh->worker();
        static::assertTrue($worker->processOne());

        $source->append([self::courseCreatedEvent('projection-resume-course', 'Second')]);
        $restarted = $fixture->refresh($catalog);
        $worker = $restarted instanceof InMemoryProjectionRefresh ? $restarted : $restarted->worker();
        static::assertTrue($worker->processOne());
        $worker->drain();
        static::assertFalse($worker->processOne());
        static::assertSame(['First', 'Second'], $projection->applied);
        static::assertSame(['projection-resume-course' => 'Second'], $projection->names);
        static::assertSame(2, $projection->flushes);
    }
}
