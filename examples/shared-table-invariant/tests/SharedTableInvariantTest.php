<?php

declare(strict_types=1);

namespace App\Tests;

use App\Concert\Persistence\ConcertSchema;
use App\Concert\State\ConcertState;
use App\Concert\Write\ChangeCapacity;
use App\Concert\Write\ReserveSeats;
use App\Concert\Write\ResizeVenue;
use App\Concert\Write\ScheduleConcert;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\StateStore\StateStore;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;

/**
 * Invariant: `seats_sold <= capacity`. Two teams write the same `concerts` row:
 *  - box office:  ReserveSeats, ChangeCapacity  through ConcertState  (capacity + seats_sold)
 *  - venue ops:   ResizeVenue                   through CapacityState (capacity only)
 *
 * The competitor runs in a second kernel (its own container, connection and unit of work), like
 * another PHP worker. Inside UnitOfWork::run() our decision is decided and buffered; the competitor
 * commits; then our flush runs.
 *
 * The first two tests assert the violation, which is what actually happens. The others show the fixes.
 *
 * @internal
 */
final class SharedTableInvariantTest extends KernelTestCase
{
    private ?Kernel $otherKernel = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::getContainer()->get(ConcertSchema::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->otherKernel?->shutdown();
        $this->otherKernel = null;
        parent::tearDown();
        restore_exception_handler();
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    /**
     * Story 1, no concurrency: the fire inspector lowers the room limit to 5 after 8 tickets were sold.
     * Venue ops enters it on their settings screen.
     */
    public function test_a_narrow_state_breaks_the_invariant_without_any_race(): void
    {
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 8));

        $this->send(new ResizeVenue('c1', 5)); // accepted: CapacityState cannot see the 8 sold seats

        self::assertSame(['capacity' => 5, 'seats_sold' => 8], $this->row('c1'), 'overbooked by 3');
        self::assertSame(-3, $this->stateStore()->load(ConcertState::class, 'c1')->seatsLeft());

        $this->expectExceptionMessage('Only -3 seat(s) left for "Jazz Night".');
        $this->send(new ReserveSeats('c1', 1));
    }

    /**
     * Story 2, a race: ops sees 6 seats sold and resizes to 7. Before the resize flushes, the box
     * office sells 2 more seats in another worker and commits. The resize flush only checks
     * `capacity = 10`, which is still true.
     */
    public function test_a_narrow_state_misses_a_concurrent_sale(): void
    {
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 6));
        $boxOffice = $this->otherWorker();

        $this->unitOfWork()->run(function () use ($boxOffice): void {
            $this->send(new ResizeVenue('c1', 7)); // decided with 6 sold, buffered
            $boxOffice->send(new ReserveSeats('c1', 2)); // committed by the other worker: 8 sold
        });

        self::assertSame(['capacity' => 7, 'seats_sold' => 8], $this->row('c1'), 'overbooked by 1, no exception');
    }

    /**
     * The same two commands in the opposite order are safe: ReserveSeats observed `capacity`, so the
     * committed resize fails its flush, and the retry refuses because only 1 seat is left.
     * Whether the invariant holds depends on which flush lands last.
     */
    public function test_the_opposite_order_is_caught_because_the_full_state_observed_capacity(): void
    {
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 6));
        $ops = $this->otherWorker();

        $this->assertConflict(function () use ($ops): void {
            $this->send(new ReserveSeats('c1', 2)); // decided with capacity 10, buffered
            $ops->send(new ResizeVenue('c1', 7)); // committed by the other worker: capacity 7
        });
        self::assertSame(['capacity' => 7, 'seats_sold' => 6], $this->row('c1'));

        $this->expectExceptionMessage('Only 1 seat(s) left for "Jazz Night".');
        $this->send(new ReserveSeats('c1', 2));
    }

    /**
     * Fix 1: every decision that writes `capacity` reads `seats_sold` too. ChangeCapacity uses the full
     * ConcertState: the race of story 2 now fails its flush, and the retry refuses with fresh data.
     */
    public function test_a_full_state_catches_the_same_race_and_the_retry_refuses(): void
    {
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 6));
        $boxOffice = $this->otherWorker();

        $this->assertConflict(function () use ($boxOffice): void {
            $this->send(new ChangeCapacity('c1', 7));
            $boxOffice->send(new ReserveSeats('c1', 2));
        });
        self::assertSame(['capacity' => 10, 'seats_sold' => 8], $this->row('c1'));

        $this->expectExceptionMessage('Capacity 7 is below the 8 seat(s) already sold.');
        $this->send(new ChangeCapacity('c1', 7));
    }

    /**
     * Fix 2, the backstop: a CHECK constraint (TableDefinition `checks`) rejects the row whoever writes
     * it. The narrow decision is still wrong, but it can no longer commit an overbooked concert.
     */
    public function test_a_check_constraint_rejects_the_narrow_state_in_both_stories(): void
    {
        self::getContainer()->get(ConcertSchema::class)->reset(withInvariantCheck: true);
        $this->send(new ScheduleConcert('c1', 'Jazz Night', 10));
        $this->send(new ReserveSeats('c1', 6));
        $boxOffice = $this->otherWorker();

        $this->assertCheckViolation(function () use ($boxOffice): void {
            $this->unitOfWork()->run(function () use ($boxOffice): void {
                $this->send(new ResizeVenue('c1', 7));
                $boxOffice->send(new ReserveSeats('c1', 2));
            });
        });
        self::assertSame(['capacity' => 10, 'seats_sold' => 8], $this->row('c1'));

        $this->assertCheckViolation(fn() => $this->send(new ResizeVenue('c1', 5)));
        self::assertSame(['capacity' => 10, 'seats_sold' => 8], $this->row('c1'));
    }

    private function send(object $command): mixed
    {
        return self::getContainer()->get(MediatorInterface::class)->send($command);
    }

    /** A second application instance: its commands commit on their own connection. */
    private function otherWorker(): MediatorInterface
    {
        $this->otherKernel = new Kernel('test', true);
        $this->otherKernel->boot();

        return $this->otherKernel->getContainer()->get('test.service_container')->get(MediatorInterface::class);
    }

    private function assertConflict(callable $work): void
    {
        try {
            $this->unitOfWork()->run($work);
        } catch (ConcurrencyException) {
            return;
        }
        self::fail('The first decision should have lost the race.');
    }

    private function assertCheckViolation(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            self::assertStringContainsString(ConcertSchema::NOT_OVERBOOKED, $e->getMessage());

            return;
        }
        self::fail('The overbooked row should have been rejected by the CHECK constraint.');
    }

    /** @return array{capacity: int, seats_sold: int} */
    private function row(string $concertId): array
    {
        $row = self::getContainer()
            ->get(Connection::class)
            ->fetchAssociative('SELECT capacity, seats_sold FROM concerts WHERE concert_id = ?', [$concertId]);
        self::assertIsArray($row);

        return ['capacity' => (int) $row['capacity'], 'seats_sold' => (int) $row['seats_sold']];
    }

    private function unitOfWork(): UnitOfWork
    {
        return self::getContainer()->get(UnitOfWork::class);
    }

    private function stateStore(): StateStore
    {
        return self::getContainer()->get(StateStore::class);
    }
}
