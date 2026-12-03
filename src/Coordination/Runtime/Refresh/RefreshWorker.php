<?php

declare(strict_types=1);

namespace Ultra\Coordination\Refresh;

use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;

final class RefreshWorker
{
    public const int DEFAULT_MAX_STEPS = 100;

    private const int CHANNEL_PAGE_SIZE = 256;

    private ?string $afterChannel = null;

    public function __construct(
        private readonly DirtyKeyTracker $dirty,
        private readonly RefreshPublication $publication,
    ) {}

    /**
     * Try one bounded page of pending channels. Remember the last channel tried so repeated turns
     * give quieter channels a chance even when a busy channel uses the entire step budget.
     *
     * @param callable(PendingKey): RefreshStep $prepare
     */
    public function runPending(callable $prepare, int $maxSteps = self::DEFAULT_MAX_STEPS): RefreshTurnResult
    {
        if ($maxSteps < 1) {
            throw new \InvalidArgumentException('The refresh step limit must be positive.');
        }

        $after = $this->afterChannel;
        $channels = $this->dirty->pendingChannels($after, self::CHANNEL_PAGE_SIZE);
        if ([] === $channels && null !== $after) {
            $after = null;
            $this->afterChannel = null;
            $channels = $this->dirty->pendingChannels(limit: self::CHANNEL_PAGE_SIZE);
        }

        $remaining = $maxSteps;
        $reason = count($channels) === self::CHANNEL_PAGE_SIZE
            ? RefreshStopReason::MoreChannels
            : RefreshStopReason::Idle;
        foreach ($channels as $channel) {
            $this->afterChannel = $channel;
            $result = $this->run($channel, $prepare, $remaining);
            $remaining -= $result->publishedSteps;
            if (0 === $remaining) {
                return new RefreshTurnResult($maxSteps, RefreshStopReason::StepLimit);
            }
            if (RefreshStopReason::Conflict === $result->stopReason) {
                $reason = RefreshStopReason::Conflict;
            }
        }

        if (null !== $after && $maxSteps === $remaining && RefreshStopReason::Idle === $reason) {
            // A competing worker may have drained the suffix. This turn did not visit the prefix.
            $reason = RefreshStopReason::MoreChannels;
        }

        return new RefreshTurnResult($maxSteps - $remaining, $reason);
    }

    /**
     * Prepare work outside the write transaction. Stop on an empty queue, a publication conflict or the step limit.
     * The tracker and publication adapter must use the same transaction resource for writes and acknowledgements.
     *
     * @param callable(PendingKey): RefreshStep $prepare
     */
    public function run(string $channel, callable $prepare, int $maxSteps = self::DEFAULT_MAX_STEPS): RefreshTurnResult
    {
        if ($maxSteps < 1) {
            throw new \InvalidArgumentException('The refresh step limit must be positive.');
        }

        for ($published = 0; $published < $maxSteps; ++$published) {
            $revision = $this->publication->revision($channel);
            $pending = $this->dirty->pendingForChannel($channel, 1)[0] ?? null;
            if (null === $pending) {
                return new RefreshTurnResult($published, RefreshStopReason::Idle);
            }

            $step = $prepare($pending);
            if ($step->acknowledge < 0 || $step->acknowledge > $pending->counter) {
                throw new \InvalidArgumentException('A refresh step may only acknowledge its observed counter.');
            }

            if (!$this->publication->publish($channel, $revision, function () use ($pending, $step): void {
                ($step->write)();
                if ($step->acknowledge > 0) {
                    $this->dirty->drainSeen($pending->channel, [$pending->key => $step->acknowledge]);
                }
            })) {
                return new RefreshTurnResult($published, RefreshStopReason::Conflict);
            }
        }

        return new RefreshTurnResult($maxSteps, RefreshStopReason::StepLimit);
    }
}
