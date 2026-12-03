<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;
use Ultra\UnitOfWork\NoTransactionManager;

final readonly class ProjectionRunner
{
    public function __construct(
        private EventStore $eventStore,
        private ProjectionSegmentRepositoryInterface $segmentRepository,
        private TransactionManager $transactionManager = new NoTransactionManager(),
        private ?ProjectionActivity $activityRepository = null,
        private ProjectionStateRepository $states = new \Ultra\Projection\InMemory\InMemoryProjectionStateRepository(),
    ) {}

    public function recoverExpiredClaims(string $projectionId): int
    {
        return $this->segmentRepository->recoverExpiredClaims($projectionId);
    }

    public function splitSegment(ProjectionRuntime $runtime, int $bucketFrom): void
    {
        $projectionId = $runtime->projectionId();
        $this->transactionManager->transactional(function () use ($runtime, $projectionId, $bucketFrom): void {
            $this->states->lockExclusive($projectionId);
            if (
                ProjectionMode::Synchronous === $runtime->definition()->mode
                && ProjectionPhase::Live === $this->states->find($projectionId)?->phase
            ) {
                throw new \LogicException('Cannot split a live synchronous projection.');
            }
            $this->segmentRepository->splitSegment($projectionId, $bucketFrom);
        }, TransactionMode::JoinOrStart);
    }

    public function mergeSegments(
        ProjectionRuntime $runtime,
        int $bucketFrom,
        int $bucketTo,
        string $ownerId,
        int $limit = 100,
    ): void {
        $this->transactionManager->transactional(function () use (
            $runtime,
            $bucketFrom,
            $bucketTo,
            $ownerId,
            $limit,
        ): void {
            $managed = ProjectionMode::Synchronous === $runtime->definition()->mode;
            if ($managed) {
                $this->states->lockRegistrationShared();
            }
            $this->states->lockExclusive($runtime->projectionId());
            if ($managed) {
                $this->assertWorkerDefinition($runtime);
                if (!$this->isReplayable($runtime)) {
                    throw new \LogicException('Cannot merge a live synchronous projection.');
                }
            }
            $this->mergeSegmentsInTransaction($runtime, $bucketFrom, $bucketTo, $ownerId, $limit);
        }, TransactionMode::JoinOrStart);
    }

    private function mergeSegmentsInTransaction(
        ProjectionRuntime $runtime,
        int $bucketFrom,
        int $bucketTo,
        string $ownerId,
        int $limit,
    ): void {
        $projectionId = $runtime->projectionId();
        $segments = $this->segmentRepository->takeSegmentsForRange($projectionId, $bucketFrom, $bucketTo, $ownerId);
        if ([] === $segments) {
            throw new \LogicException(sprintf(
                'Cannot merge [%d-%d] for projection "%s": no matching segments found.',
                $bucketFrom,
                $bucketTo,
                $projectionId,
            ));
        }

        $targetCheckpoint = $this->mergeCheckpoint(...array_map(
            static fn(ProjectionSegment $segment): Checkpoint => $segment->checkpoint,
            $segments,
        ));

        foreach ($segments as $segment) {
            $checkpoint = $segment->checkpoint;
            $query = $runtime->definition()->streamQueryForSegment($segment->bucketFrom, $segment->bucketTo);

            while ($checkpoint->serialize() !== $targetCheckpoint->serialize()) {
                $result = $this->eventStore->load($query, $checkpoint, $targetCheckpoint, $limit);
                $this->transactionManager->transactional(function () use ($runtime, $result): void {
                    if (ProjectionMode::Synchronous === $runtime->definition()->mode) {
                        $this->assertWorkerDefinition($runtime);
                    }
                    $runtime->applyBatch($result->events);
                }, TransactionMode::JoinOrStart);

                if ($result->checkpoint->serialize() === $checkpoint->serialize()) {
                    throw new \LogicException(sprintf(
                        'Projection merge for "%s" [%d-%d] could not advance segment [%d-%d] to the target checkpoint.',
                        $projectionId,
                        $bucketFrom,
                        $bucketTo,
                        $segment->bucketFrom,
                        $segment->bucketTo,
                    ));
                }

                $checkpoint = $result->checkpoint;
            }
        }

        $this->segmentRepository->replaceSegmentsWithMergedSegment(
            $projectionId,
            $bucketFrom,
            $bucketTo,
            $targetCheckpoint,
        );
    }

    /** @return list<ProjectionSegment> */
    public function listSegments(string $projectionId): array
    {
        return $this->segmentRepository->listSegments($projectionId);
    }

    /** @return list<ProjectionSegment> */
    public function availableSegments(string $projectionId): array
    {
        return $this->segmentRepository->availableSegments($projectionId);
    }

    public function claimSegment(ProjectionRuntime $runtime, int $bucketFrom, string $workerId): ?ProjectionSegment
    {
        $projectionId = $runtime->projectionId();
        if (ProjectionMode::Asynchronous === $runtime->definition()->mode) {
            return $this->segmentRepository->claimSegment($projectionId, $bucketFrom, $workerId);
        }

        return $this->transactionManager->transactional(function () use (
            $projectionId,
            $bucketFrom,
            $workerId,
        ): ?ProjectionSegment {
            $this->states->lockShared($projectionId);
            if (ProjectionPhase::Live === $this->states->find($projectionId)?->phase) {
                return null;
            }

            return $this->segmentRepository->claimSegment($projectionId, $bucketFrom, $workerId);
        }, TransactionMode::JoinOrStart);
    }

    public function ensureInitialized(ProjectionRuntime $runtime): void
    {
        $definition = $runtime->definition();
        if (ProjectionMode::Synchronous === $definition->mode) {
            $existing = $this->states->find($definition->projectionId);
            if (null !== $existing) {
                $this->assertCompatibleState($runtime, $existing);

                return;
            }
        }
        $this->transactionManager->transactional(function () use ($definition, $runtime): void {
            if (ProjectionMode::Synchronous === $definition->mode) {
                $this->states->lockRegistrationExclusive();
                $this->states->lockExclusive($definition->projectionId);
                $state = $this->states->find($definition->projectionId);
                if (null !== $state) {
                    $this->assertCompatibleState($runtime, $state);

                    return;
                }
                $this->states->save(
                    new ProjectionState(
                        $definition->projectionId,
                        1,
                        ProjectionPhase::Building,
                        $definition->fingerprint,
                    ),
                );
            }
            $created = $this->segmentRepository->ensureInitialized($definition->projectionId);
            if ($created) {
                $runtime->initialize();
            }
        }, TransactionMode::JoinOrStart);
    }

    public function deleteProjection(ProjectionRuntime $runtime): void
    {
        $definition = $runtime->definition();
        $this->transactionManager->transactional(function () use ($definition, $runtime): void {
            if (ProjectionMode::Synchronous === $definition->mode) {
                if (null === $this->states->find($definition->projectionId)) {
                    $this->states->lockRegistrationExclusive();
                } else {
                    $this->states->lockRegistrationShared();
                }
                $this->states->lockExclusive($definition->projectionId);
                $previous = $this->states->find($definition->projectionId);
                $this->states->save(
                    new ProjectionState(
                        $definition->projectionId,
                        ($previous->generation ?? 0) + 1,
                        ProjectionPhase::Building,
                        $definition->fingerprint,
                    ),
                );
            }
            $runtime->reset();
            $this->segmentRepository->deleteProjection($definition->projectionId);
            if (ProjectionMode::Synchronous === $definition->mode) {
                $this->segmentRepository->ensureInitialized($definition->projectionId);
                $runtime->initialize();
            }
        }, TransactionMode::JoinOrStart);
    }

    public function isReplayable(ProjectionRuntime $runtime): bool
    {
        return (
            ProjectionMode::Asynchronous === $runtime->definition()->mode
            || ProjectionPhase::Live !== $this->states->find($runtime->projectionId())?->phase
        );
    }

    private function assertWorkerDefinition(ProjectionRuntime $runtime): void
    {
        $this->states->lockRegistrationShared();
        $state = $this->states->find($runtime->projectionId());
        if (null !== $state) {
            $this->assertCompatibleState($runtime, $state);
            if (ProjectionPhase::Live === $state->phase) {
                throw new \LogicException('A live synchronous projection cannot be replayed by a worker.');
            }
        }
    }

    private function assertCompatibleState(ProjectionRuntime $runtime, ProjectionState $state): void
    {
        if ($runtime->definition()->fingerprint !== $state->fingerprint) {
            throw new \LogicException('Projection definition changed; explicitly reset the projection before replay.');
        }
    }

    public function runClaimedOnce(
        ProjectionRuntime $runtime,
        string $projectionId,
        int $bucketFrom,
        string $workerId,
        int $limit = 100,
    ): ProjectionRunResult {
        return $this->runClaimedBatches($runtime, $projectionId, $bucketFrom, $workerId, $limit)->current();
    }

    /**
     * Initialize once and yield each batch result until catch-up, loss of the claim or the batch limit.
     * The last allowed batch releases its claim even if the segment has more events.
     *
     * @return \Generator<int, ProjectionRunResult, void, void>
     */
    public function runClaimedBatches(
        ProjectionRuntime $runtime,
        string $projectionId,
        int $bucketFrom,
        string $workerId,
        int $limit = 100,
        ?int $maxBatches = null,
    ): \Generator {
        if ($projectionId !== $runtime->projectionId()) {
            throw new \InvalidArgumentException('Runtime and claimed projection must match.');
        }

        yield from $this->runBatches($runtime, $bucketFrom, $workerId, $limit, $maxBatches);
    }

    /** @return \Generator<int, ProjectionRunResult, void, void> */
    public function runFullRangeBatches(
        ProjectionRuntime $runtime,
        string $workerId,
        int $limit = 100,
        ?int $maxBatches = null,
    ): \Generator {
        return $this->runBatches($runtime, null, $workerId, $limit, $maxBatches);
    }

    /**
     * A null start requires a free or expired segment covering the full range on the first claim.
     *
     * @return \Generator<int, ProjectionRunResult, void, void>
     */
    private function runBatches(
        ProjectionRuntime $runtime,
        ?int $bucketFrom,
        string $workerId,
        int $limit,
        ?int $maxBatches,
    ): \Generator {
        if (null !== $maxBatches && $maxBatches < 1) {
            throw new \InvalidArgumentException('The projection batch limit must be positive.');
        }
        if (null !== $bucketFrom || ProjectionMode::Synchronous === $runtime->definition()->mode) {
            $this->ensureInitialized($runtime);
        }
        $projectionId = $runtime->projectionId();
        $observation = null;
        do {
            $releaseClaim = null !== $maxBatches && 0 === --$maxBatches;
            try {
                $result = $this->runInitializedBatch(
                    $runtime,
                    $projectionId,
                    $bucketFrom,
                    $workerId,
                    $limit,
                    $observation,
                    $releaseClaim,
                );
            } catch (ProjectionClaimLost) {
                $result = new ProjectionRunResult(0, false, null);
            }
            yield $result;
        } while ($result->claimedSegment && !$result->caughtUp && !$releaseClaim);
    }

    /** @param array{counters: array<int, int>, bucketTo: int, checkpoint: Checkpoint, ...}|null $observation */
    private function runInitializedBatch(
        ProjectionRuntime $runtime,
        string $projectionId,
        ?int $bucketFrom,
        string $workerId,
        int $limit,
        ?array &$observation,
        bool $releaseClaim,
    ): ProjectionRunResult {
        if (ProjectionMode::Asynchronous === $runtime->definition()->mode) {
            return $this->runClaimedOnceBatch(
                $runtime,
                $projectionId,
                $bucketFrom,
                $workerId,
                $limit,
                $observation,
                $releaseClaim,
            );
        }

        return $this->transactionManager->transactional(function () use (
            $runtime,
            $projectionId,
            $bucketFrom,
            $workerId,
            $limit,
            &$observation,
            $releaseClaim,
        ): ProjectionRunResult {
            $this->states->lockRegistrationShared();
            $this->states->lockShared($projectionId);
            $state = $this->states->find($projectionId);
            if (null === $state || ProjectionPhase::Live === $state->phase) {
                return new ProjectionRunResult(0, false, null);
            }
            $this->assertCompatibleState($runtime, $state);

            return $this->runClaimedOnceBatch(
                $runtime,
                $projectionId,
                $bucketFrom,
                $workerId,
                $limit,
                $observation,
                $releaseClaim,
            );
        }, TransactionMode::JoinOrStart);
    }

    /** @param array{counters: array<int, int>, bucketTo: int, checkpoint: Checkpoint, ...}|null $observation */
    private function runClaimedOnceBatch(
        ProjectionRuntime $runtime,
        string $projectionId,
        ?int $bucketFrom,
        string $workerId,
        int $limit,
        ?array &$observation,
        bool $releaseClaim,
    ): ProjectionRunResult {
        // The observation belongs to the first claim. Subsequent batches can only renew it.
        if (null === $bucketFrom && null === $observation) {
            $segment = $this->segmentRepository->claimFullRangeSegment($projectionId, $workerId);
            if (null === $segment && ProjectionMode::Asynchronous === $runtime->definition()->mode) {
                // A successful claim already proves that the segment has been initialized.
                $this->ensureInitialized($runtime);
                $segment = $this->segmentRepository->claimFullRangeSegment($projectionId, $workerId);
            }
        } else {
            $segment = $this->segmentRepository->claimSegment(
                $projectionId,
                $bucketFrom ?? 0,
                $workerId,
                requireOwned: null !== $observation,
            );
        }
        if (null === $segment) {
            return new ProjectionRunResult(0, false, null);
        }

        try {
            $seenCounters = $observation['counters'] ?? [];
            if (null === $observation) {
                if (null === $this->activityRepository) {
                    throw new \LogicException(
                        'ProjectionRunner requires projection activity to run claimed projection work.',
                    );
                }

                foreach ($this->activityRepository->pendingInSegment(
                    $segment->projectionId,
                    $segment->bucketFrom,
                    $segment->bucketTo,
                ) as $pendingKey) {
                    $seenCounters[(int) $pendingKey->key] = $pendingKey->counter;
                }
            } elseif (
                $segment->bucketTo !== $observation['bucketTo']
                || $segment->checkpoint->serialize() !== $observation['checkpoint']->serialize()
            ) {
                // A reused worker ID can resume on a different segment or checkpoint.
                $seenCounters = [];
            }

            $query = $runtime->definition()->streamQueryForSegment($segment->bucketFrom, $segment->bucketTo);
            $result = $this->eventStore->load($query, $segment->checkpoint, null, $limit);
            $caughtUp = !$result->hasMore;

            $acknowledgedBuckets = $this->applyClaimedBatch(
                $runtime,
                $segment,
                $result,
                $workerId,
                $caughtUp,
                $seenCounters,
                $releaseClaim,
            );

            $observation = [
                'counters' => $seenCounters,
                'bucketTo' => $segment->bucketTo,
                'checkpoint' => $result->checkpoint,
            ];

            return new ProjectionRunResult(
                processedEvents: count($result->events),
                claimedSegment: true,
                segment: $segment,
                caughtUp: $caughtUp,
                acknowledgedBuckets: $acknowledgedBuckets,
            );
        } catch (\Throwable $e) {
            if (!$e instanceof ProjectionClaimLost) {
                $this->segmentRepository->releaseClaimedSegment($segment, $workerId);
            }

            throw $e;
        }
    }

    /**
     * Replay a projection from event 0: drop its state and checkpoints, then
     * stream every event from the event store back through its handlers until
     * all segments are caught up.
     *
     * Intended for tests and one-shot offline rebuilds. Uses the same
     * transactional, segment-claimed backfill path as `backfillClaimedOnce`
     * — no bucket-activity coordination, no event-arrival semantics. The
     * caller owns the event store; this method does not wait for new events.
     *
     * Returns the total number of events processed.
     */
    public function replayFromBeginning(ProjectionRuntime $runtime, string $workerId = 'replay', int $limit = 100): int
    {
        $projectionId = $runtime->projectionId();

        $this->deleteProjection($runtime);
        $this->ensureInitialized($runtime);

        $totalEvents = 0;
        while (true) {
            $progressed = false;
            foreach ($this->listSegments($projectionId) as $segment) {
                // Loop this segment until caught up. `backfillClaimedOnce`
                // claims with `$workerId`; the same worker can re-claim its
                // own in-progress lease, so successive calls advance the
                // checkpoint batch by batch until `caughtUp` is true.
                while (true) {
                    $result = $this->backfillClaimedOnce(
                        $runtime,
                        $projectionId,
                        $segment->bucketFrom,
                        $workerId,
                        $limit,
                    );
                    if (!$result->claimedSegment) {
                        // Held by a different worker; skip this round.
                        break;
                    }
                    $totalEvents += $result->processedEvents;
                    if ($result->processedEvents > 0) {
                        $progressed = true;
                    }
                    if ($result->caughtUp) {
                        break;
                    }
                }
            }
            if (!$progressed) {
                break;
            }
        }

        return $totalEvents;
    }

    public function backfillClaimedOnce(
        ProjectionRuntime $runtime,
        string $projectionId,
        int $bucketFrom,
        string $workerId,
        int $limit = 100,
    ): ProjectionRunResult {
        if ($projectionId !== $runtime->projectionId()) {
            throw new \InvalidArgumentException('Runtime and claimed projection must match.');
        }
        $this->ensureInitialized($runtime);
        try {
            if (ProjectionMode::Asynchronous === $runtime->definition()->mode) {
                return $this->backfillClaimedOnceBatch($runtime, $projectionId, $bucketFrom, $workerId, $limit);
            }

            return $this->transactionManager->transactional(function () use (
                $runtime,
                $projectionId,
                $bucketFrom,
                $workerId,
                $limit,
            ): ProjectionRunResult {
                $this->states->lockRegistrationShared();
                $this->states->lockShared($projectionId);
                $state = $this->states->find($projectionId);
                if (null === $state || ProjectionPhase::Live === $state->phase) {
                    return new ProjectionRunResult(0, false, null);
                }
                $this->assertCompatibleState($runtime, $state);

                return $this->backfillClaimedOnceBatch($runtime, $projectionId, $bucketFrom, $workerId, $limit);
            }, TransactionMode::JoinOrStart);
        } catch (ProjectionClaimLost) {
            return new ProjectionRunResult(0, false, null);
        }
    }

    private function backfillClaimedOnceBatch(
        ProjectionRuntime $runtime,
        string $projectionId,
        int $bucketFrom,
        string $workerId,
        int $limit,
    ): ProjectionRunResult {
        $segment = $this->segmentRepository->claimSegment($projectionId, $bucketFrom, $workerId);
        if (null === $segment) {
            return new ProjectionRunResult(0, false, null);
        }

        try {
            $query = $runtime->definition()->streamQueryForSegment($segment->bucketFrom, $segment->bucketTo);
            $result = $this->eventStore->load($query, $segment->checkpoint, null, $limit);
            $caughtUp = !$result->hasMore;

            $this->applyClaimedBatch($runtime, $segment, $result, $workerId, $caughtUp);

            return new ProjectionRunResult(
                processedEvents: count($result->events),
                claimedSegment: true,
                segment: $segment,
                caughtUp: $caughtUp,
            );
        } catch (\Throwable $e) {
            if (!$e instanceof ProjectionClaimLost) {
                $this->segmentRepository->releaseClaimedSegment($segment, $workerId);
            }

            throw $e;
        }
    }

    /** @param array<int, int>|null $seenCounters Backfill has no activity observation. */
    private function applyClaimedBatch(
        ProjectionRuntime $runtime,
        ProjectionSegment $segment,
        LoadResult $result,
        string $workerId,
        bool $caughtUp,
        ?array $seenCounters = null,
        bool $releaseClaim = false,
    ): int {
        return $this->transactionManager->transactional(function () use (
            $runtime,
            $segment,
            $result,
            $workerId,
            $caughtUp,
            $seenCounters,
            $releaseClaim,
        ): int {
            if (ProjectionMode::Synchronous === $runtime->definition()->mode) {
                $this->assertWorkerDefinition($runtime);
            }
            $runtime->applyBatch($result->events);
            $acknowledged = $this->segmentRepository->completeClaimedSegment(
                $segment,
                $result->checkpoint,
                $workerId,
                $caughtUp,
                activity: $caughtUp && null !== $seenCounters ? $this->activityRepository?->tracker : null,
                seenCounters: $seenCounters ?? [],
                releaseClaim: $releaseClaim,
            );
            if (null === $acknowledged) {
                throw new ProjectionClaimLost();
            }

            return $acknowledged;
        }, TransactionMode::JoinOrStart);
    }

    private function mergeCheckpoint(Checkpoint ...$checkpoints): Checkpoint
    {
        $highest = $checkpoints[0] ?? Checkpoint::beginning();

        foreach ($checkpoints as $checkpoint) {
            $comparison = $highest->gapFloor->compareTo($checkpoint->gapFloor);
            if ($comparison < 0) {
                $highest = $checkpoint;

                continue;
            }

            if (0 === $comparison) {
                $highest = new Checkpoint($highest->gapFloor, [...$highest->gapSeqNos, ...$checkpoint->gapSeqNos]);
            }
        }

        return $highest;
    }
}
