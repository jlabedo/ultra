<?php

declare(strict_types=1);

namespace App\Tests;

use App\Concert\Write\RenameConcert;
use App\Concert\Write\ReserveSeats;
use App\Concert\Write\ScheduleConcert;
use App\Concert\Write\WarnLowSeats;
use App\Concert\Write\WarnLowSeatsFromAvailability;

/**
 * The opposite mistake: mapping too much. A decision that reads the `concerts` row without writing it
 * still has every mapped optimistic column checked at flush. Columns its rule ignores then cause
 * false conflicts: a rollback and a retry that would have reached the same decision.
 *
 * Rule: raise a low seats alert when 2 seats or fewer are left. It depends on `capacity` and
 * `seats_sold`, not on `name`.
 *
 * @internal
 */
final class ReadOnlyDecisionConflictTest extends ConcertTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 8));
    }

    /**
     * WarnLowSeats reads the full ConcertState. Marketing renames the concert before the alert
     * flushes: `name` is part of the check, so the alert is rolled back although 2 seats are still left.
     */
    public function test_a_wide_read_conflicts_with_a_change_the_rule_ignores(): void
    {
        $marketing = $this->otherWorker();

        $this->assertConflict(function () use ($marketing): void {
            $this->send(new WarnLowSeats('c1')); // decided on name 'Jazz Night', buffered
            $marketing->send(new RenameConcert('c1', 'Jazz Night (Late Show)')); // committed
        });
        self::assertNull($this->alert('c1'), 'the alert was rolled back with the failed flush');

        $this->send(new WarnLowSeats('c1')); // the retry reaches the same decision
        self::assertSame(2, $this->alert('c1'));
    }

    /** The same race through SeatAvailabilityState: `name` is not observed, so the alert commits. */
    public function test_a_read_limited_to_the_rule_columns_ignores_that_change(): void
    {
        $marketing = $this->otherWorker();

        $this->unitOfWork()->run(function () use ($marketing): void {
            $this->send(new WarnLowSeatsFromAvailability('c1'));
            $marketing->send(new RenameConcert('c1', 'Jazz Night (Late Show)'));
        });

        self::assertSame(2, $this->alert('c1'));
    }

    /**
     * The narrow read still protects what the rule depends on: a concurrent sale changes
     * `seats_sold`, so the alert decided on 2 seats left fails, and the retry records 1.
     */
    public function test_a_read_limited_to_the_rule_columns_still_conflicts_with_a_sale(): void
    {
        $boxOffice = $this->otherWorker();

        $this->assertConflict(function () use ($boxOffice): void {
            $this->send(new WarnLowSeatsFromAvailability('c1')); // decided on 2 seats left
            $boxOffice->send(new ReserveSeats('c1', 1)); // committed: 1 seat left
        });
        self::assertNull($this->alert('c1'));

        $this->send(new WarnLowSeatsFromAvailability('c1'));
        self::assertSame(1, $this->alert('c1'));
    }

    private function alert(string $concertId): ?int
    {
        $seatsLeft = $this->connection()->fetchOne('SELECT seats_left FROM low_seats_alerts WHERE concert_id = ?', [
            $concertId,
        ]);

        return false === $seatsLeft ? null : (int) $seatsLeft;
    }
}
