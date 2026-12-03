<?php

declare(strict_types=1);

namespace Ultra\Projection\Coordination;

use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionRunResult;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\ProjectionSegment;
use Ultra\Time\ClockInterface;
use Ultra\Time\DatePoint;
use Ultra\Time\Duration;
use Ultra\Time\SystemClock;

final readonly class ProjectionCoordinator
{
    /**
     * Coordinator-lease key for the single global projection coordinator.
     */
    public const string COORDINATOR_KEY = 'projection-coordinator';

    private const int LEASE_SECONDS = 60;
    private const int RENEW_AFTER_SECONDS = 30;

    public function __construct(
        private ProjectionCatalog $catalog,
        private ProjectionRunner $runner,
        private ProjectionActivity $activity,
        private CoordinatorLease $leaseRepository,
        private ProjectionActivatorInterface $activator,
        private ProjectionScalingPolicyInterface $scalingPolicy = new DefaultProjectionScalingPolicy(),
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /** A local batch budget pauses unfinished segments at their last committed checkpoint. */
    public function run(
        string $workerId,
        int $batchSize = 100,
        int $maxCycles = 32,
        ?int $maxBatches = null,
    ): ProjectionCoordinatorResult {
        if (null !== $maxBatches && $maxBatches < 1) {
            throw new \InvalidArgumentException('The projection batch limit must be positive.');
        }
        $renewAt = $this->clock->now()->add(Duration::seconds(self::RENEW_AFTER_SECONDS));
        $acquiredLease = $this->leaseRepository->acquire(
            self::COORDINATOR_KEY,
            $workerId,
            Duration::seconds(self::LEASE_SECONDS),
        );
        if (!$acquiredLease) {
            return new ProjectionCoordinatorResult(false, 0, 0, 0, retryRecommended: true);
        }

        $processedEvents = 0;
        $acknowledgedBuckets = 0;
        $requestedWorkerActivations = 0;
        $processedBatches = 0;
        $sawReplayableActivity = false;
        $localPlan = [];

        try {
            for ($cycle = 0; $cycle < $maxCycles && $maxBatches !== $processedBatches; ++$cycle) {
                $this->renewIfDue($workerId, $renewAt);
                $remainingBatches = null === $maxBatches ? null : $maxBatches - $processedBatches;

                if ($this->scalingPolicy instanceof DefaultProjectionScalingPolicy) {
                    $freshPlan = [] === $localPlan;
                    if ($freshPlan) {
                        $localPlan = $this->groupByProjection($this->activity->affected());
                    }

                    $claimed = false;
                    foreach ($this->runLocalAssignment(
                        $localPlan,
                        $workerId,
                        $batchSize,
                        $remainingBatches,
                        $sawReplayableActivity,
                    ) as $result) {
                        $claimed = true;
                        ++$processedBatches;
                        $processedEvents += $result->processedEvents;
                        $acknowledgedBuckets += $result->acknowledgedBuckets;
                        if (!$result->caughtUp && $maxBatches !== $processedBatches) {
                            $this->renewIfDue($workerId, $renewAt);
                        }
                    }
                    if (!$claimed && $freshPlan) {
                        break;
                    }

                    continue;
                }

                $affectedBuckets = $this->activity->affected();
                if ([] === $affectedBuckets) {
                    break;
                }

                $additionalWorkers = $this->scalingPolicy->additionalWorkersRequested($affectedBuckets);
                $localAssignment = null;
                $remoteAssignments = 0;
                $claimedAny = false;

                foreach ($this->groupByProjection($affectedBuckets) as $id => $projectionBuckets) {
                    $runtime = $this->catalog->runtime($id);
                    if (!$this->runner->isReplayable($runtime)) {
                        $this->drainObsoleteActivity($id, $projectionBuckets);

                        continue;
                    }

                    $sawReplayableActivity = true;
                    $this->runner->ensureInitialized($runtime);
                    $this->runner->recoverExpiredClaims($id);
                    $this->splitUntilSegmentCount($runtime, $additionalWorkers + 1);

                    foreach ($this->runner->availableSegments($id) as $segment) {
                        $pending = $this->activity->pendingInSegment($id, $segment->bucketFrom, $segment->bucketTo);
                        if ([] === $pending) {
                            continue;
                        }

                        if (null !== $localAssignment && $remoteAssignments >= $additionalWorkers) {
                            continue;
                        }
                        $claimWorkerId = null === $localAssignment
                            ? $workerId
                            : $this->workerIdFor($workerId, $id, $segment->bucketFrom);

                        $claimedSegment = $this->runner->claimSegment($runtime, $segment->bucketFrom, $claimWorkerId);
                        if (null === $claimedSegment) {
                            continue;
                        }

                        $claimedAny = true;
                        if (null === $localAssignment) {
                            $localAssignment = [$runtime, $id, $segment->bucketFrom, $workerId];

                            continue;
                        }

                        $this->activator->activateWorker($id, $segment->bucketFrom, $claimWorkerId);
                        ++$remoteAssignments;
                        ++$requestedWorkerActivations;
                    }
                }

                if (null !== $localAssignment) {
                    [$runtime, $id, $bucketFrom, $claimWorkerId] = $localAssignment;
                    foreach ($this->runner->runClaimedBatches(
                        $runtime,
                        $id,
                        $bucketFrom,
                        $claimWorkerId,
                        $batchSize,
                        $remainingBatches,
                    ) as $result) {
                        if (!$result->claimedSegment) {
                            break;
                        }
                        ++$processedBatches;
                        $processedEvents += $result->processedEvents;
                        $acknowledgedBuckets += $result->acknowledgedBuckets;
                        if (!$result->caughtUp && $maxBatches !== $processedBatches) {
                            $this->renewIfDue($workerId, $renewAt);
                        }
                    }
                }

                if (!$claimedAny && null === $localAssignment) {
                    break;
                }
            }
        } finally {
            $this->leaseRepository->release(self::COORDINATOR_KEY, $workerId);
        }

        return new ProjectionCoordinatorResult(
            true,
            $processedEvents,
            $acknowledgedBuckets,
            $requestedWorkerActivations,
            $processedBatches,
            retryRecommended: 0 === $processedBatches && 0 === $requestedWorkerActivations && $sawReplayableActivity,
        );
    }

    private function renewIfDue(string $workerId, DatePoint &$renewAt): void
    {
        $now = $this->clock->now();
        if ($now >= $renewAt) {
            $this->leaseRepository->renew(self::COORDINATOR_KEY, $workerId, Duration::seconds(self::LEASE_SECONDS));
            $renewAt = $now->add(Duration::seconds(self::RENEW_AFTER_SECONDS));
        }
    }

    /**
     * Consume candidates from the same poll across local assignments. Claim only when ready to run.
     *
     * @param array<string, list<PendingKey>> $plan
     *
     * @return \Generator<int, ProjectionRunResult, void, void>
     */
    private function runLocalAssignment(
        array &$plan,
        string $workerId,
        int $batchSize,
        ?int $maxBatches,
        bool &$sawReplayableActivity,
    ): \Generator {
        foreach ($plan as $projectionId => $projectionBuckets) {
            unset($plan[$projectionId]);
            $runtime = $this->catalog->runtime($projectionId);
            if (!$this->runner->isReplayable($runtime)) {
                $this->drainObsoleteActivity($projectionId, $projectionBuckets);

                continue;
            }

            $sawReplayableActivity = true;
            foreach ($this->localAssignments($runtime, $workerId, $batchSize, $maxBatches) as $batches) {
                $claimed = false;
                foreach ($batches as $result) {
                    if (!$result->claimedSegment) {
                        break;
                    }
                    $claimed = true;

                    yield $result;
                }
                if ($claimed) {
                    return;
                }
            }
        }
    }

    /** @return \Generator<int, iterable<ProjectionRunResult>, void, void> */
    private function localAssignments(
        ProjectionRuntime $runtime,
        string $workerId,
        int $batchSize,
        ?int $maxBatches,
    ): \Generator {
        yield $this->runner->runFullRangeBatches($runtime, $workerId, $batchSize, $maxBatches);

        $projectionId = $runtime->projectionId();
        $this->runner->recoverExpiredClaims($projectionId);
        $segments = $this->runner->listSegments($projectionId);
        if ([] === $segments) {
            yield $this->runner->runClaimedBatches($runtime, $projectionId, 0, $workerId, $batchSize, $maxBatches);

            return;
        }

        foreach ($segments as $segment) {
            if (null !== $segment->workerId) {
                continue;
            }
            // For the full range, the global poll already found work for this segment.
            if (
                0 === $segment->bucketFrom && 255 === $segment->bucketTo
                || [] !== $this->activity->pendingInSegment($projectionId, $segment->bucketFrom, $segment->bucketTo)
            ) {
                yield $this->runner->runClaimedBatches(
                    $runtime,
                    $projectionId,
                    $segment->bucketFrom,
                    $workerId,
                    $batchSize,
                    $maxBatches,
                );
            }
        }
    }

    /** @param list<PendingKey> $projectionBuckets */
    private function drainObsoleteActivity(string $projectionId, array $projectionBuckets): void
    {
        $seen = [];
        foreach ($projectionBuckets as $activity) {
            $seen[(int) $activity->key] = $activity->counter;
        }
        $this->activity->drainSeen($projectionId, $seen);
    }

    /**
     * @param list<PendingKey> $activities
     *
     * @return array<string, list<PendingKey>>
     */
    private function groupByProjection(array $activities): array
    {
        $grouped = [];

        foreach ($activities as $activity) {
            $grouped[$activity->channel][] = $activity;
        }

        return $grouped;
    }

    private function splitUntilSegmentCount(ProjectionRuntime $runtime, int $targetSegmentCount): void
    {
        $projectionId = $runtime->projectionId();
        while (count($this->runner->listSegments($projectionId)) < $targetSegmentCount) {
            $candidate = $this->largestSplittableSegment($projectionId);
            if (null === $candidate) {
                return;
            }

            $this->runner->splitSegment($runtime, $candidate->bucketFrom);
        }
    }

    private function largestSplittableSegment(string $projectionId): ?ProjectionSegment
    {
        $candidates = array_filter(
            $this->runner->listSegments($projectionId),
            static fn(ProjectionSegment $segment): bool => (
                null === $segment->workerId
                && $segment->bucketTo > $segment->bucketFrom
            ),
        );
        usort(
            $candidates,
            static fn(ProjectionSegment $left, ProjectionSegment $right): int => (
                ($right->bucketTo - $right->bucketFrom) <=> ($left->bucketTo - $left->bucketFrom)
            ),
        );

        return $candidates[0] ?? null;
    }

    private function workerIdFor(string $coordinatorWorkerId, string $projectionId, int $bucketFrom): string
    {
        return sprintf('%s-%s-%d', $coordinatorWorkerId, $projectionId, $bucketFrom);
    }
}
