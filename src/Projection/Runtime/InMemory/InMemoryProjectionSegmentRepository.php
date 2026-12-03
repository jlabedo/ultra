<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\EventStore\Checkpoint;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemorySequence;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Projection\ProjectionSegment;
use Ultra\Projection\ProjectionSegmentRepositoryInterface;
use Ultra\Time\ClockInterface;
use Ultra\Time\DatePoint;
use Ultra\Time\Duration;
use Ultra\Time\SystemClock;

final class InMemoryProjectionSegmentRepository implements ProjectionSegmentRepositoryInterface
{
    /** @var InMemoryArray<array<string, array<int, array{bucketFrom: int, bucketTo: int, checkpoint: Checkpoint, workerId: null|string, leaseExpiresAt: null|DatePoint, claimVersion?: string}>>> */
    private readonly InMemoryArray $segments;
    private readonly InMemorySequence $claimSequence;

    public function __construct(
        private ClockInterface $clock = new SystemClock(),
        ?InMemoryStorage $storage = null,
    ) {
        /** @var array<string, array<int, array{bucketFrom: int, bucketTo: int, checkpoint: Checkpoint, workerId: null|string, leaseExpiresAt: null|DatePoint, claimVersion?: string}>> $segments */
        $segments = [];
        $this->segments = $storage?->array(self::class, $segments) ?? new InMemoryArray($segments);
        $this->claimSequence = $storage?->sequence(self::class . ':claims') ?? new InMemorySequence();
    }

    public function ensureInitialized(string $projectionId): bool
    {
        if (isset($this->segments->values[$projectionId]) && [] !== $this->segments->values[$projectionId]) {
            return false;
        }

        $this->segments->values[$projectionId] = [
            0 => [
                'bucketFrom' => 0,
                'bucketTo' => 255,
                'checkpoint' => Checkpoint::beginning(),
                'workerId' => null,
                'leaseExpiresAt' => null,
            ],
        ];

        return true;
    }

    public function deleteProjection(string $projectionId): void
    {
        unset($this->segments->values[$projectionId]);
    }

    public function claimSegment(
        string $projectionId,
        int $bucketFrom,
        string $workerId,
        ?Duration $leaseDuration = null,
        bool $requireOwned = false,
    ): ?ProjectionSegment {
        $leaseDuration ??= Duration::seconds(60);
        $row = $this->segments->values[$projectionId][$bucketFrom] ?? null;
        if (null === $row || $row['workerId'] !== $workerId && ($requireOwned || null !== $row['workerId'])) {
            return null;
        }

        $row['workerId'] = $workerId;
        $row['leaseExpiresAt'] = $this->clock->now()->add($leaseDuration);
        $row['claimVersion'] = (string) $this->claimSequence->next();
        $this->segments->values[$projectionId][$bucketFrom] = $row;

        return $this->toSegment($projectionId, $row, $row['claimVersion']);
    }

    public function claimFullRangeSegment(
        string $projectionId,
        string $workerId,
        Duration $leaseDuration = new Duration(seconds: 60),
    ): ?ProjectionSegment {
        $row = $this->segments->values[$projectionId][0] ?? null;
        $now = $this->clock->now();
        if (
            null === $row
            || 255 !== $row['bucketTo']
            || null !== $row['workerId'] && (null === $row['leaseExpiresAt'] || $row['leaseExpiresAt'] >= $now)
        ) {
            return null;
        }

        $row['workerId'] = $workerId;
        $row['leaseExpiresAt'] = $now->add($leaseDuration);
        $row['claimVersion'] = (string) $this->claimSequence->next();
        $this->segments->values[$projectionId][0] = $row;

        return $this->toSegment($projectionId, $row, $row['claimVersion']);
    }

    /** @param array<int, int> $seenCounters */
    public function completeClaimedSegment(
        ProjectionSegment $segment,
        Checkpoint $checkpoint,
        string $workerId,
        bool $caughtUp,
        ?Duration $leaseDuration = null,
        ?DirtyKeyTracker $activity = null,
        array $seenCounters = [],
        bool $releaseClaim = false,
    ): ?int {
        $leaseDuration ??= Duration::seconds(60);
        $row = $this->segments->values[$segment->projectionId][$segment->bucketFrom] ?? null;
        $now = $this->clock->now();
        if (
            null === $row
            || $row['workerId'] !== $workerId
            || $row['bucketTo'] !== $segment->bucketTo
            || null !== $segment->claimVersion
            && (
                ($row['claimVersion'] ?? null) !== $segment->claimVersion
                || null === $row['leaseExpiresAt']
                || $row['leaseExpiresAt'] < $now
            )
        ) {
            return null;
        }

        $release = $caughtUp || $releaseClaim;
        $row['checkpoint'] = $checkpoint;
        $row['leaseExpiresAt'] = $release ? null : $now->add($leaseDuration);
        unset($row['claimVersion']);
        if ($release) {
            $row['workerId'] = null;
        }

        $this->segments->values[$segment->projectionId][$segment->bucketFrom] = $row;

        return $caughtUp && [] !== $seenCounters
            ? $activity?->drainSeen($segment->projectionId, $seenCounters) ?? 0
            : 0;
    }

    public function releaseClaimedSegment(ProjectionSegment $segment, string $workerId): void
    {
        $row = $this->segments->values[$segment->projectionId][$segment->bucketFrom] ?? null;
        if (
            null === $row
            || $row['workerId'] !== $workerId
            || $row['bucketTo'] !== $segment->bucketTo
            || null !== $segment->claimVersion && ($row['claimVersion'] ?? null) !== $segment->claimVersion
        ) {
            return;
        }

        $row['workerId'] = null;
        $row['leaseExpiresAt'] = null;
        unset($row['claimVersion']);
        $this->segments->values[$segment->projectionId][$segment->bucketFrom] = $row;
    }

    public function recoverExpiredClaims(string $projectionId): int
    {
        $recovered = 0;

        foreach (array_keys($this->segments->values[$projectionId] ?? []) as $bucketFrom) {
            $row = $this->segments->values[$projectionId][$bucketFrom];
            if (null === $row['workerId']) {
                continue;
            }

            if (null === $row['leaseExpiresAt'] || $row['leaseExpiresAt'] >= $this->clock->now()) {
                continue;
            }

            $row['workerId'] = null;
            $row['leaseExpiresAt'] = null;
            unset($row['claimVersion']);
            $this->segments->values[$projectionId][$bucketFrom] = $row;
            ++$recovered;
        }

        return $recovered;
    }

    public function splitSegment(string $projectionId, int $bucketFrom): void
    {
        $row = $this->segments->values[$projectionId][$bucketFrom] ?? null;
        if (null === $row) {
            throw new \InvalidArgumentException(sprintf(
                'Segment [%d] not found for projection "%s".',
                $bucketFrom,
                $projectionId,
            ));
        }

        $this->finalizeSplit($this->toSegment($projectionId, $row), $row['checkpoint']);
    }

    public function listSegments(string $projectionId): array
    {
        $rows = $this->segments->values[$projectionId] ?? [];
        ksort($rows);

        return array_map(fn(array $row): ProjectionSegment => $this->toSegment(
            $projectionId,
            $row,
        ), array_values($rows));
    }

    public function takeSegmentsForRange(
        string $projectionId,
        int $bucketFrom,
        int $bucketTo,
        string $ownerId,
        ?Duration $leaseDuration = null,
    ): array {
        $leaseDuration ??= Duration::seconds(60);
        $segments = $this->segmentsForRange($projectionId, $bucketFrom, $bucketTo);
        $this->assertSegmentsExactlyCoverRange($projectionId, $segments, $bucketFrom, $bucketTo);

        foreach ($segments as $segment) {
            $row = $this->segments->values[$projectionId][$segment->bucketFrom];
            $row['workerId'] = $ownerId;
            $row['leaseExpiresAt'] = $this->clock->now()->add($leaseDuration);
            unset($row['claimVersion']);
            $this->segments->values[$projectionId][$segment->bucketFrom] = $row;
        }

        return $segments;
    }

    public function replaceSegmentsWithMergedSegment(
        string $projectionId,
        int $bucketFrom,
        int $bucketTo,
        Checkpoint $checkpoint,
    ): void {
        $segments = $this->segmentsForRange($projectionId, $bucketFrom, $bucketTo);
        if ([] === $segments) {
            throw new \LogicException(sprintf(
                'Cannot merge [%d-%d] for projection "%s": no matching segments found.',
                $bucketFrom,
                $bucketTo,
                $projectionId,
            ));
        }

        $this->assertSegmentsExactlyCoverRange($projectionId, $segments, $bucketFrom, $bucketTo);

        foreach ($segments as $segment) {
            unset($this->segments->values[$projectionId][$segment->bucketFrom]);
        }

        $this->segments->values[$projectionId][$bucketFrom] = [
            'bucketFrom' => $bucketFrom,
            'bucketTo' => $bucketTo,
            'checkpoint' => $checkpoint,
            'workerId' => null,
            'leaseExpiresAt' => null,
        ];
        ksort($this->segments->values[$projectionId]);
    }

    public function availableSegments(string $projectionId): array
    {
        return array_values(array_filter(
            $this->listSegments($projectionId),
            static fn(ProjectionSegment $segment): bool => null === $segment->workerId,
        ));
    }

    private function finalizeSplit(ProjectionSegment $segment, Checkpoint $checkpoint): void
    {
        $rangeSize = $segment->bucketTo - $segment->bucketFrom + 1;
        if ($rangeSize < 2) {
            throw new \LogicException(sprintf(
                'Segment [%d-%d] is at minimum granularity and cannot be split.',
                $segment->bucketFrom,
                $segment->bucketTo,
            ));
        }

        $mid = $segment->bucketFrom + intdiv($rangeSize, 2);
        unset($this->segments->values[$segment->projectionId][$segment->bucketFrom]);

        $this->segments->values[$segment->projectionId][$segment->bucketFrom] = [
            'bucketFrom' => $segment->bucketFrom,
            'bucketTo' => $mid - 1,
            'checkpoint' => $checkpoint,
            'workerId' => null,
            'leaseExpiresAt' => null,
        ];
        $this->segments->values[$segment->projectionId][$mid] = [
            'bucketFrom' => $mid,
            'bucketTo' => $segment->bucketTo,
            'checkpoint' => $checkpoint,
            'workerId' => null,
            'leaseExpiresAt' => null,
        ];
        ksort($this->segments->values[$segment->projectionId]);
    }

    /** @return list<ProjectionSegment> */
    private function segmentsForRange(string $projectionId, int $bucketFrom, int $bucketTo): array
    {
        return array_values(array_map(
            fn(array $row): ProjectionSegment => $this->toSegment($projectionId, $row),
            array_filter(
                $this->segments->values[$projectionId] ?? [],
                static fn(array $row): bool => $row['bucketFrom'] >= $bucketFrom && $row['bucketTo'] <= $bucketTo,
            ),
        ));
    }

    /**
     * @param list<ProjectionSegment> $segments
     */
    private function assertSegmentsExactlyCoverRange(
        string $projectionId,
        array $segments,
        int $bucketFrom,
        int $bucketTo,
    ): void {
        usort(
            $segments,
            static fn(ProjectionSegment $left, ProjectionSegment $right): int => (
                $left->bucketFrom <=> $right->bucketFrom
            ),
        );

        $next = $bucketFrom;
        foreach ($segments as $segment) {
            if ($segment->bucketFrom !== $next) {
                throw new \LogicException(sprintf(
                    'Cannot merge [%d-%d] for projection "%s": segments do not cover the range.',
                    $bucketFrom,
                    $bucketTo,
                    $projectionId,
                ));
            }

            $next = $segment->bucketTo + 1;
        }

        if ($next !== ($bucketTo + 1)) {
            throw new \LogicException(sprintf(
                'Cannot merge [%d-%d] for projection "%s": segments do not cover the range.',
                $bucketFrom,
                $bucketTo,
                $projectionId,
            ));
        }
    }

    /**
     * @param array{bucketFrom: int, bucketTo: int, checkpoint: Checkpoint, workerId: null|string, leaseExpiresAt: null|DatePoint, claimVersion?: string} $row
     */
    private function toSegment(string $projectionId, array $row, ?string $claimVersion = null): ProjectionSegment
    {
        return new ProjectionSegment(
            $projectionId,
            $row['bucketFrom'],
            $row['bucketTo'],
            $row['checkpoint'],
            $row['workerId'],
            $claimVersion,
        );
    }
}
