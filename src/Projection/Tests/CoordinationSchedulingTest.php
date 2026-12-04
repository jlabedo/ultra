<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\EventStore\BucketHasher;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\LoadResult;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Coordination\DefaultProjectionScalingPolicy;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\Coordination\ProjectionCoordinator;
use Ultra\Projection\Coordination\ProjectionMaintenance;
use Ultra\Projection\Coordination\ProjectionScalingPolicyInterface;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\CallbackEventStore;
use Ultra\Projection\Tests\Support\CoordinatorProjection;
use Ultra\Projection\Tests\Support\CountingDirtyKeyTracker;
use Ultra\Projection\Tests\Support\CountingLeaseRepository;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\RuntimeProjection;
use Ultra\Projection\Tests\Support\SecondaryRuntimeProjection;
use Ultra\Projection\Tests\Support\TrackingProjection;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
#[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
final class CoordinationSchedulingTest extends ProjectionTestCase
{
    protected function setUp(): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
    }

    private const string KEY = 'projections';
    private const string CLOCK_START = '2024-01-01T00:00:00+00:00';

    #[TestWith([false], 'unbounded')]
    #[TestWith([true], 'paused at the local batch limit')]
    public function test_scaling_claims_remote_work_while_the_leader_processes_its_own_segment(bool $bounded): void
    {
        $fixture = $this->fixture('memory');
        $projection = new CoordinatorProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $eventStore = $fixture->store;
        $segments = $fixture->segments;
        $activity = $fixture->activity;
        $leases = $fixture->leases;
        $activator = $fixture->activator;
        $coordinator = $fixture->coordinator($runtime, new readonly class implements ProjectionScalingPolicyInterface {
            public function additionalWorkersRequested(array $affectedBuckets): int
            {
                return 2;
            }
        });

        $firstCourse = self::courseIdInBucketRange(0, 63);
        $secondCourse = self::courseIdInBucketRange(64, 127);
        $thirdCourse = self::courseIdInBucketRange(128, 255);
        $eventStore->append([
            self::courseEvent($firstCourse, 'Math'),
            self::courseEvent($firstCourse, 'Geometry'),
            self::courseEvent($secondCourse, 'Science'),
            self::courseEvent($thirdCourse, 'Physics'),
        ]);

        $activity->bump('coordinator_projection', BucketHasher::bucketFor($firstCourse));
        $activity->bump('coordinator_projection', BucketHasher::bucketFor($secondCourse));
        $activity->bump('coordinator_projection', BucketHasher::bucketFor($thirdCourse));

        $result = $bounded
            ? $coordinator->run('coordinator-1', batchSize: 1, maxBatches: 1)
            : $coordinator->run('coordinator-1');

        static::assertTrue($result->acquiredLease);
        static::assertSame($bounded ? 1 : 2, $result->processedEvents);
        static::assertSame($bounded ? 0 : 1, $result->acknowledgedBuckets);
        static::assertSame(2, $result->requestedWorkerActivations);
        static::assertSame([$firstCourse => $bounded ? 'Math' : 'Geometry'], $projection->names);
        $assigned = $segments->listSegments('coordinator_projection');
        static::assertCount(3, $assigned);
        static::assertNull($assigned[0]->workerId);
        $owners = array_column($assigned, 'workerId', 'bucketFrom');
        $remoteClaims = $activator->workerClaims();
        static::assertCount(2, $remoteClaims);
        foreach ($remoteClaims as $claim) {
            static::assertSame($claim['workerId'], $owners[$claim['bucketFrom']]);
        }
        static::assertFalse($leases->hasLiveCoordinator(self::KEY));
    }

    public function test_an_existing_leader_prevents_a_contender_from_processing_work(): void
    {
        $fixture = $this->fixture('memory');
        $projection = new CoordinatorProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $eventStore = $fixture->store;
        $activity = $fixture->activity;
        $leases = $fixture->leases;
        $activator = $fixture->activator;
        $coordinator = $fixture->coordinator($runtime);

        static::assertTrue($leases->acquire(self::KEY, 'other-worker'));

        $eventStore->append([
            self::courseEvent('alpha', 'Math'),
        ]);
        $activity->bump('coordinator_projection', BucketHasher::bucketFor('alpha'));

        $result = $coordinator->run('coordinator-1');

        static::assertFalse($result->acquiredLease);
        static::assertSame(0, $result->processedEvents);
        static::assertSame(0, $result->acknowledgedBuckets);
        static::assertSame(0, $result->requestedWorkerActivations);
        static::assertSame([], $projection->names);
        static::assertSame([], $activator->workerClaims());
        static::assertSame(MaintenanceResult::Retry, new ProjectionMaintenance($coordinator)->run('worker-1', 1));
    }

    public function test_the_leader_respects_a_live_initial_segment_claim_and_takes_it_over_after_expiry(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable(self::CLOCK_START));
        $fixture = $this->fixture('memory', $clock);
        $projection = new CoordinatorProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $coordinator = $fixture->coordinator($runtime);
        $projectionId = $runtime->projectionId();

        $fixture->store->append([self::courseEvent('alpha', 'Math')]);
        $fixture->activity->bump($projectionId, BucketHasher::bucketFor('alpha'));
        $fixture->segments->ensureInitialized($projectionId);
        static::assertNotNull($fixture->segments->claimSegment($projectionId, 0, 'worker-1', Duration::seconds(30)));
        $clock->sleep(Duration::seconds(30));

        $live = $coordinator->run('worker-1', maxCycles: 1);

        static::assertTrue($live->acquiredLease);
        static::assertSame(0, $live->processedEvents);
        static::assertSame(0, $live->acknowledgedBuckets);
        static::assertSame([], $projection->names);
        static::assertSame('worker-1', $fixture->segments->listSegments($projectionId)[0]->workerId);
        static::assertSame(MaintenanceResult::Retry, new ProjectionMaintenance($coordinator)->run('worker-2', 1));

        $clock->sleep(Duration::seconds(1));
        $expired = $coordinator->run('worker-2', maxCycles: 1);

        static::assertTrue($expired->acquiredLease);
        static::assertSame(1, $expired->processedEvents);
        static::assertSame(1, $expired->acknowledgedBuckets);
        static::assertSame(['alpha' => 'Math'], $projection->names);
        static::assertNull($fixture->segments->listSegments($projectionId)[0]->workerId);
        static::assertSame([], $fixture->activity->pendingInSegment($projectionId, 0, 255));
    }

    #[TestWith([true], 'owned with pending buckets')]
    #[TestWith([false], 'available without pending buckets')]
    public function test_the_leader_skips_earlier_segments_without_available_work(bool $earlierSegmentOwned): void
    {
        $fixture = $this->fixture('memory');
        $projection = new CoordinatorProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $eventStore = $fixture->store;
        $segments = $fixture->segments;
        $activity = $fixture->activity;
        $coordinator = $fixture->coordinator($runtime);

        $segments->ensureInitialized('coordinator_projection');
        $segments->splitSegment('coordinator_projection', 0);

        $leftCourse = self::courseIdInBucketRange(0, 127);
        $rightCourse = self::courseIdInBucketRange(128, 255);
        $leftBucket = BucketHasher::bucketFor($leftCourse);
        $rightBucket = BucketHasher::bucketFor($rightCourse);

        if ($earlierSegmentOwned) {
            static::assertNotNull($segments->claimSegment('coordinator_projection', 0, 'other-worker'));
            $activity->bump('coordinator_projection', $leftBucket);
        }

        $eventStore->append([
            self::courseEvent($leftCourse, 'Ignored'),
            self::courseEvent($rightCourse, 'Physics'),
        ]);

        $activity->bump('coordinator_projection', $rightBucket);

        $result = $coordinator->run('coordinator-1', maxCycles: 1);

        static::assertTrue($result->acquiredLease);
        static::assertSame(1, $result->processedEvents);
        static::assertSame(1, $result->acknowledgedBuckets);
        static::assertSame([$rightCourse => 'Physics'], $projection->names);

        $remaining = $activity->pendingInSegment('coordinator_projection', 0, 255);

        static::assertSame(
            $earlierSegmentOwned ? [(string) $leftBucket] : [],
            array_map(static fn(PendingKey $pending): string => $pending->key, $remaining),
        );
    }

    public function test_the_leader_finishes_its_local_batches_before_the_next_cycle(): void
    {
        $fixture = $this->fixture('memory');
        $projection = new CoordinatorProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $eventStore = $fixture->store;
        $activity = $fixture->activity;
        $coordinator = $fixture->coordinator($runtime);
        $bucket = BucketHasher::bucketFor('alpha');

        $eventStore->append([
            self::courseEvent('alpha', 'Math'),
            self::courseEvent('alpha', 'Advanced Math'),
        ]);
        $activity->bump('coordinator_projection', $bucket);

        $firstResult = $coordinator->run('coordinator-1', batchSize: 1, maxCycles: 1);

        static::assertSame(2, $firstResult->processedEvents);
        static::assertSame(1, $firstResult->acknowledgedBuckets);
        static::assertSame([], $activity->pendingInSegment('coordinator_projection', 0, 255));
        static::assertSame(['alpha' => 'Advanced Math'], $projection->names);
    }

    #[DataProvider('backends')]
    public function test_a_bounded_maintenance_pass_leaves_activity_for_another_worker_to_resume(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $projection = new CoordinatorProjection();
        $otherProjection = new RuntimeProjection();
        $normalizer = new UltraNormalizer();
        $runtime = new ProjectionRuntime($projection, $normalizer);
        $otherRuntime = new ProjectionRuntime($otherProjection, $normalizer);
        $projectionId = $runtime->projectionId();
        $coordinator = new ProjectionCoordinator(
            new ProjectionCatalog($runtime, $otherRuntime),
            $fixture->runner,
            $fixture->activity,
            $fixture->leases,
            $fixture->activator,
        );
        $maintenance = new ProjectionMaintenance($coordinator, batchSize: 1);

        $fixture->store->append([
            self::courseEvent('alpha', 'Math'),
            self::courseEvent('alpha', 'Algebra'),
            self::courseEvent('alpha', 'Geometry'),
            new Event('course.created', ['courseId' => 'beta', 'name' => 'Physics'], ['courseId' => 'beta']),
        ]);
        $fixture->activity->bump($projectionId, BucketHasher::bucketFor('alpha'));
        $fixture->activity->bump($otherRuntime->projectionId(), BucketHasher::bucketFor('beta'));

        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker-1', 2));
        static::assertSame(['alpha' => 'Algebra'], $projection->names);
        static::assertCount(1, $fixture->activity->pendingInSegment($projectionId, 0, 255));
        static::assertNull($fixture->segments->listSegments($projectionId)[0]->workerId);

        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker-2', 1));
        static::assertSame(['alpha' => 'Geometry'], $projection->names);
        static::assertSame([], $fixture->activity->pendingInSegment($projectionId, 0, 255));
        static::assertSame([], $otherProjection->names);
        static::assertCount(1, $fixture->activity->pendingInSegment($otherRuntime->projectionId(), 0, 255));

        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker-2', 1));
        static::assertSame(['beta' => 'Physics'], $otherProjection->names);
        static::assertSame(MaintenanceResult::Idle, $maintenance->run('worker-2', 1));
    }

    public function test_an_empty_poll_stops_and_releases_the_leader_lease(): void
    {
        $fixture = $this->fixture('memory');
        $runtime = new ProjectionRuntime(new CoordinatorProjection(), new UltraNormalizer());
        $catalog = new ProjectionCatalog($runtime);
        $leases = new CountingLeaseRepository();
        $tracker = new CountingDirtyKeyTracker();
        $activity = new ProjectionActivity($tracker);
        $activator = $fixture->activator;
        $runner = new ProjectionRunner($fixture->store, $fixture->segments, activityRepository: $activity);
        $coordinator = new ProjectionCoordinator(
            $catalog,
            $runner,
            $activity,
            $leases,
            $activator,
            clock: new StatickClock(new \DateTimeImmutable(self::CLOCK_START)),
        );

        $result = $coordinator->run('coordinator-1', maxCycles: 3);

        static::assertTrue($result->acquiredLease);
        static::assertSame(0, $result->processedEvents);
        static::assertSame(0, $result->acknowledgedBuckets);
        static::assertSame(0, $result->requestedWorkerActivations);
        static::assertSame(1, $leases->acquireCalls);
        static::assertSame(0, $leases->renewCalls);
        static::assertSame(1, $leases->releaseCalls);
        static::assertSame(1, $tracker->pendingCalls);
        static::assertSame(0, $tracker->pendingForChannelCalls);
        static::assertSame([], $activator->workerClaims());
    }

    public function test_an_unproductive_cycle_stops_without_spinning_on_owned_segments(): void
    {
        $fixture = $this->fixture('memory');
        $runtime = new ProjectionRuntime(new CoordinatorProjection(), new UltraNormalizer());
        $catalog = new ProjectionCatalog($runtime);
        $segments = $fixture->segments;
        $segments->ensureInitialized('coordinator_projection');

        $bucket = BucketHasher::bucketFor('alpha');
        static::assertNotNull($segments->claimSegment('coordinator_projection', 0, 'other-worker'));

        $tracker = new CountingDirtyKeyTracker();
        $tracker->bump('coordinator_projection', (string) $bucket);
        $activity = new ProjectionActivity($tracker);
        $leases = new CountingLeaseRepository();
        $activator = $fixture->activator;
        $runner = new ProjectionRunner($fixture->store, $segments, activityRepository: $activity);
        $coordinator = new ProjectionCoordinator(
            $catalog,
            $runner,
            $activity,
            $leases,
            $activator,
            clock: new StatickClock(new \DateTimeImmutable(self::CLOCK_START)),
        );

        $result = $coordinator->run('coordinator-1', maxCycles: 3);

        static::assertTrue($result->acquiredLease);
        static::assertSame(0, $result->processedEvents);
        static::assertSame(0, $result->acknowledgedBuckets);
        static::assertSame(0, $result->requestedWorkerActivations);
        static::assertSame(1, $tracker->pendingCalls);
        static::assertSame(0, $leases->renewCalls);
        static::assertSame(1, $leases->releaseCalls);
        static::assertSame(0, $tracker->pendingForChannelCalls);
    }

    public function test_the_leader_renews_its_lease_between_batches_and_cycles_when_due(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable(self::CLOCK_START));
        $store = new InMemoryEventStore();
        $renewals = 0;
        $leases = $this->createStub(CoordinatorLease::class);
        $leases
            ->method('acquire')
            ->willReturnCallback(static function () use ($clock): bool {
                $clock->sleep(Duration::seconds(10));

                return true;
            });
        $leases
            ->method('renew')
            ->willReturnCallback(static function () use ($clock, &$renewals): void {
                ++$renewals;
                $clock->sleep(Duration::seconds(10));
            });

        // The first four loads reach 29 s and 30 s into the first two lease windows.
        // The fifth finishes the first projection at the next renewal threshold.
        $elapsedPerLoad = [19, 1, 19, 1, 20, 0];
        $renewalsBeforeLoads = [];
        $eventStore = $this->createStub(EventStore::class);
        $eventStore
            ->method('load')
            ->willReturnCallback(static function (mixed ...$arguments) use (
                $store,
                $clock,
                $elapsedPerLoad,
                &$renewals,
                &$renewalsBeforeLoads,
            ): LoadResult {
                $clock->sleep(Duration::seconds($elapsedPerLoad[count($renewalsBeforeLoads)]));
                $renewalsBeforeLoads[] = $renewals;

                return $store->load(...$arguments);
            });
        $store->append([
            ...array_fill(0, 5, self::courseEvent('alpha', 'Math')),
            new Event('course.created', ['courseId' => 'beta', 'name' => 'Physics'], ['courseId' => 'beta']),
        ]);
        $container = $this
            ->projectionUltraLight($eventStore, new InMemoryProjectionImplementation($clock))
            ->withClass(CoordinatorProjection::class, RuntimeProjection::class)
            ->withService($clock, ClockInterface::class)
            ->withService($leases, CoordinatorLease::class)
            ->withExtension(new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container->setAlias(ProjectionExtension::COORDINATOR_LEASE_ID, CoordinatorLease::class);
                }
            })
            ->boot();
        $activity = $container->projectionActivity();
        $activity->bump('coordinator_projection', BucketHasher::bucketFor('alpha'));
        $activity->bump('runtime_projection', BucketHasher::bucketFor('beta'));

        $result = $container->projectionCoordinator()->run('coordinator-1', batchSize: 1, maxCycles: 2);

        static::assertSame(6, $result->processedEvents);
        static::assertSame([0, 0, 1, 1, 2, 3], $renewalsBeforeLoads);
        static::assertSame(3, $renewals);
    }

    /** @param list<?string> $expectedActivityReads */
    #[TestWith([32, 4, [null, 'runtime_projection', 'secondary_runtime_projection', null], 0], 'catch-up')]
    #[TestWith([1, 2, [null, 'runtime_projection'], 2], 'one cycle')]
    #[TestWith([32, 3, [null, 'runtime_projection', 'secondary_runtime_projection'], 2, 3], 'three batches')]
    public function test_the_leader_plans_multiple_projections_from_one_global_activity_read(
        int $maxCycles,
        int $expectedProcessedEvents,
        array $expectedActivityReads,
        int $remainingSecondaryBuckets,
        ?int $maxBatches = null,
    ): void {
        $primaryProjection = new RuntimeProjection();
        $secondaryProjection = new SecondaryRuntimeProjection();
        $tracker = new CountingDirtyKeyTracker();
        $container = $this
            ->projectionUltraLight()
            ->withService($primaryProjection, RuntimeProjection::class)
            ->withService($secondaryProjection, SecondaryRuntimeProjection::class)
            ->withService($tracker)
            ->withBundle(new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container->setAlias(ProjectionExtension::DIRTY_KEY_TRACKER_ID, CountingDirtyKeyTracker::class);
                }
            })
            ->boot();
        $eventStore = $container->eventStore();
        $activity = $container->projectionActivity();
        $coordinator = $container->projectionCoordinator();

        $events = [
            new Event('course.created', ['courseId' => 'course-1', 'name' => 'Math'], ['courseId' => 'course-1']),
            new Event('course.created', ['courseId' => 'course-2', 'name' => 'Physics'], ['courseId' => 'course-2']),
        ];

        $eventStore->append($events);

        $result = $coordinator->run('coordinator-1', batchSize: 1, maxCycles: $maxCycles, maxBatches: $maxBatches);

        static::assertTrue($result->acquiredLease);
        static::assertSame($expectedProcessedEvents, $result->processedEvents);
        static::assertSame(4 - $remainingSecondaryBuckets, $result->acknowledgedBuckets);
        static::assertSame(0, $result->requestedWorkerActivations);
        static::assertSame($expectedActivityReads, $tracker->pendingReadChannels);
        static::assertSame(['course-1' => 'Math', 'course-2' => 'Physics'], $primaryProjection->names);
        static::assertSame([], $activity->pendingInSegment('runtime_projection', 0, 255));
        static::assertCount($remainingSecondaryBuckets, $activity->pendingInSegment(
            'secondary_runtime_projection',
            0,
            255,
        ));
    }

    public function test_the_leader_refreshes_the_plan_when_a_remaining_projection_is_claimed(): void
    {
        $fixture = $this->fixture('memory');
        $first = new CoordinatorProjection();
        $owned = new RuntimeProjection();
        $late = new TrackingProjection();
        $normalizer = new UltraNormalizer();
        $catalog = new ProjectionCatalog(
            new ProjectionRuntime($first, $normalizer),
            new ProjectionRuntime($owned, $normalizer),
            new ProjectionRuntime($late, $normalizer),
        );
        $fixture->segments->ensureInitialized('runtime_projection');
        $fixture->store->append([
            self::courseEvent('alpha', 'Math'),
            new Event('course.created', ['courseId' => 'beta', 'name' => 'Physics'], ['courseId' => 'beta']),
        ]);
        $fixture->activity->bump('coordinator_projection', BucketHasher::bucketFor('alpha'));
        $fixture->activity->bump('runtime_projection', BucketHasher::bucketFor('beta'));

        $eventStore = new CallbackEventStore($fixture->store, static function () use ($fixture): void {
            static::assertNotNull($fixture->segments->claimSegment('runtime_projection', 0, 'other-worker'));
            $fixture->store->append([self::courseCreatedEvent('gamma', 'Science')]);
            $fixture->activity->bump('tracking_projection', BucketHasher::bucketFor('gamma'));
        });
        $runner = new ProjectionRunner($eventStore, $fixture->segments, activityRepository: $fixture->activity);
        $coordinator = new ProjectionCoordinator(
            $catalog,
            $runner,
            $fixture->activity,
            $fixture->leases,
            $fixture->activator,
        );

        $result = $coordinator->run('coordinator-1');

        static::assertSame(2, $result->processedEvents);
        static::assertSame(2, $result->acknowledgedBuckets);
        static::assertSame(['alpha' => 'Math'], $first->names);
        static::assertSame([], $owned->names);
        static::assertSame(['Science'], $late->applied);
        static::assertSame('other-worker', $fixture->segments->listSegments('runtime_projection')[0]->workerId);
        static::assertSame(
            ['runtime_projection'],
            array_map(static fn(PendingKey $pending): string => $pending->channel, $fixture->activity->affected()),
        );
    }

    public function test_default_scaling_keeps_work_on_the_leader(): void
    {
        $policy = new DefaultProjectionScalingPolicy();

        static::assertSame(0, $policy->additionalWorkersRequested([new PendingKey('runtime_projection', '12', 3)]));
    }

    private static function courseEvent(string $id, string $name): Event
    {
        return new Event('coordinator.course.created', ['courseId' => $id, 'name' => $name], ['courseId' => $id]);
    }
}
