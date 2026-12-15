<?php

declare(strict_types=1);

namespace Ultra\Time\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\StatickClock;
use Ultra\Time\SystemClock;

/** @internal */
#[CoversClass(StatickClock::class)]
#[CoversClass(Instant::class)]
#[CoversClass(SystemClock::class)]
final class ClockProgressionTest extends TestCase
{
    public function test_controlled_time_can_advance_and_be_reset_without_changing_previous_readings(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-04-22 10:11:12.123456', new \DateTimeZone('UTC')));
        $before = $clock->now();
        static::assertSame('2026-04-22 10:11:12.123456', $before->format('Y-m-d H:i:s.u'));

        $clock->sleep(Duration::seconds(30));

        static::assertSame('2026-04-22 10:11:42.123456', $clock->now()->format('Y-m-d H:i:s.u'));
        static::assertSame('2026-04-22 10:11:12.123456', $before->format('Y-m-d H:i:s.u'));

        $reset = new \DateTimeImmutable('2026-04-22 12:00:00', new \DateTimeZone('UTC'));
        $clock->setNow($reset);

        static::assertSame($reset, $clock->now());
        static::assertSame('2026-04-22 12:00:00.000000', $clock->now()->format('Y-m-d H:i:s.u'));
        static::assertTrue($clock->instant()->equals(Instant::fromDateTime($reset)));
    }

    public function test_sleep_advances_the_instant_by_elapsed_time_across_a_clock_change(): void
    {
        $clock = new StatickClock(new \DateTimeImmutable('2026-03-28 12:00:00', new \DateTimeZone('Europe/Paris')));
        $before = $clock->instant();
        $clock->sleep(new Duration(days: 1, microseconds: 1_001));

        static::assertSame('2026-03-28T11:00:00Z', (string) $before);
        static::assertSame('2026-03-29T11:00:00.001001Z', (string) $clock->instant());
        static::assertSame('2026-03-29 13:00:00.001001 Europe/Paris', $clock->now()->format('Y-m-d H:i:s.u e'));
    }

    public function test_system_clock_returns_native_dates_and_instants_between_the_surrounding_readings(): void
    {
        $before = new \DateTimeImmutable('now');
        $clock = new SystemClock();
        $now = $clock->now();
        $instant = $clock->instant();
        $after = new \DateTimeImmutable('now');

        static::assertSame(\DateTimeImmutable::class, $now::class);
        static::assertGreaterThanOrEqual($before, $now);
        static::assertLessThanOrEqual($after, $now);
        static::assertGreaterThanOrEqual($now, $instant->toDateTimeImmutable());
        static::assertLessThanOrEqual($after, $instant->toDateTimeImmutable());
    }

    public function test_system_sleep_rejects_negative_durations(): void
    {
        $this->expectException(\ValueError::class);

        new SystemClock()->sleep(Duration::microseconds(-1));
    }

    public function test_system_sleep_waits_for_the_requested_duration(): void
    {
        $before = hrtime(true);
        new SystemClock()->sleep(Duration::milliseconds(20));

        static::assertGreaterThanOrEqual(20_000_000, hrtime(true) - $before);
    }
}
