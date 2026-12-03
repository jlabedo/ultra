<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\TestCase;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshMaintenance;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshStopReason;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;

/** @internal */
#[CoversNamespace('Ultra\Coordination')]
final class RefreshMaintenanceTest extends TestCase
{
    public function test_a_busy_channel_cannot_use_consecutive_turns_while_another_channel_is_pending(): void
    {
        $dirty = new InMemoryDirtyKeyTracker();
        $publication = new InMemoryRefreshPublication();
        $worker = new RefreshWorker($dirty, $publication);
        $dirty->bumpMany([
            ['channel' => 'busy', 'key' => 'long_scan'],
            ['channel' => 'quiet', 'key' => 'change'],
        ]);
        $handler = $this->createStub(RefreshHandler::class);
        $handler
            ->method('prepare')
            ->willReturnCallback(
                static fn(PendingKey $key) => new RefreshStep(
                    static function (): void {},
                    'busy' === $key->channel ? 0 : $key->counter,
                ),
            );
        $maintenance = new RefreshMaintenance($worker, $handler);

        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker', 1));
        static::assertSame(1, $publication->revision('busy'));
        static::assertSame(0, $publication->revision('quiet'));
        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker', 1));
        static::assertSame(1, $publication->revision('busy'));
        static::assertSame(1, $publication->revision('quiet'));
        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker', 1));
        static::assertSame(2, $publication->revision('busy'));
    }

    public function test_turns_resume_with_channels_beyond_the_discovery_page(): void
    {
        $dirty = new InMemoryDirtyKeyTracker();
        $worker = new RefreshWorker($dirty, new InMemoryRefreshPublication());
        for ($index = 0; $index < 257; ++$index) {
            $dirty->bump(sprintf('channel-%03d', $index), 'key');
        }
        $prepare = static fn(PendingKey $key) => new RefreshStep(static function (): void {}, $key->counter);

        $first = $worker->runPending($prepare, maxSteps: 257);
        static::assertSame(256, $first->publishedSteps);
        static::assertSame(RefreshStopReason::MoreChannels, $first->stopReason);
        static::assertSame(['channel-256'], $dirty->pendingChannels());
        $second = $worker->runPending($prepare, maxSteps: 257);
        static::assertSame(1, $second->publishedSteps);
        static::assertSame(RefreshStopReason::Idle, $second->stopReason);
        static::assertSame([], $dirty->pendingChannels());
    }

    public function test_a_drained_suffix_does_not_report_the_entire_tracker_idle(): void
    {
        $store = new InMemoryDirtyKeyTracker();
        $store->bump('busy', 'long_scan');
        $store->bump('quiet', 'change');
        $tracker = $this->createStub(DirtyKeyTracker::class);
        $tracker
            ->method('pendingChannels')
            ->willReturnCallback(static function (?string $after, int $limit) use ($store): array {
                $channels = $store->pendingChannels($after, $limit);
                if ('busy' === $after) {
                    $store->drainSeen('quiet', ['change' => 1]);
                }

                return $channels;
            });
        $tracker->method('pendingForChannel')->willReturnCallback($store->pendingForChannel(...));
        $worker = new RefreshWorker($tracker, new InMemoryRefreshPublication());
        $prepare = static fn(PendingKey $key) => new RefreshStep(static function (): void {}, 0);

        static::assertSame(1, $worker->runPending($prepare, maxSteps: 1)->publishedSteps);
        static::assertSame(RefreshStopReason::MoreChannels, $worker->runPending($prepare, maxSteps: 1)->stopReason);
        static::assertSame(1, $worker->runPending($prepare, maxSteps: 1)->publishedSteps);
    }

    public function test_maintenance_uses_the_refresh_budget_when_no_budget_is_supplied(): void
    {
        $dirty = new InMemoryDirtyKeyTracker();
        $publication = new InMemoryRefreshPublication();
        $worker = new RefreshWorker($dirty, $publication);
        $handler = $this->createStub(RefreshHandler::class);
        $handler
            ->method('prepare')
            ->willReturnCallback(static fn(PendingKey $key) => new RefreshStep(static function (): void {}, 0));
        $maintenance = new RefreshMaintenance($worker, $handler);

        static::assertSame(MaintenanceResult::Idle, $maintenance->run('worker'));
        $dirty->bump('account', 'long_scan');
        static::assertSame(MaintenanceResult::Progressed, $maintenance->run('worker'));
        static::assertSame(100, $publication->revision('account'));
    }
}
