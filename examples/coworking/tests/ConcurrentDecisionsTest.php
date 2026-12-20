<?php

declare(strict_types=1);

namespace App\Tests;

use App\Booking\Domain\Slot;
use App\Booking\StateStoreDirect\BookingService as DirectBookingService;
use App\Booking\StateStoreDirect\Repository\BookingRepository as DirectBookingRepository;
use App\Kernel;
use App\Tests\Driver\BookingDriver;
use App\Tests\Driver\EventSourcedDriver;
use App\Tests\Driver\StateStoreDirectDriver;
use App\Tests\Driver\StateStoreDriver;
use Psr\Container\ContainerInterface;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\StateStore\StateStore;
use Ultra\UnitOfWork\UnitOfWork;

/**
 * Races are simulated deterministically: the first decision is loaded and buffered inside an open unit of work,
 * then a second kernel (its own connection) commits a competing decision before the first one flushes.
 *
 * The classic flavor has no equivalent test: its safety comes from pessimistic locks, and a lock only shows up
 * with two truly concurrent processes.
 *
 * @internal
 */
final class ConcurrentDecisionsTest extends CoworkingKernelTestCase
{
    private ?Kernel $otherKernel = null;

    protected function tearDown(): void
    {
        $this->otherKernel?->shutdown();
        $this->otherKernel = null;

        parent::tearDown();
    }

    public static function flavors(): iterable
    {
        yield 'event sourced' => ['eventSourced'];
        yield 'state store' => ['stateStore'];
        yield 'state store direct' => ['stateStoreDirect'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flavors')]
    public function test_a_concurrent_booking_of_the_same_slot_is_rejected(string $flavor): void
    {
        [$first, $second] = $this->drivers($flavor);
        $this->given($first);

        $this->assertLosesRace(
            fn() => $first->book('b1', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00')),
            fn() => $second->book('b2', 'blue', 'grace', Slot::of('2026-09-10 10:30', '2026-09-10 11:30')),
        );

        self::assertSame(['b2'], $first->bookingsOnDay('blue', '2026-09-10'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flavors')]
    public function test_a_concurrent_booking_draining_the_same_quota_is_rejected(string $flavor): void
    {
        [$first, $second] = $this->drivers($flavor);
        $this->given($first, monthlyMinutes: 60);

        $this->assertLosesRace(
            fn() => $first->book('b1', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00')),
            fn() => $second->book('b2', 'red', 'grace', Slot::of('2026-09-11 10:00', '2026-09-11 11:00')),
        );

        self::assertSame(60, $first->usedMinutes('acme', '2026-09'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flavors')]
    public function test_a_booking_decided_on_a_quota_lowered_concurrently_is_rejected(string $flavor): void
    {
        [$first, $second] = $this->drivers($flavor);
        $this->given($first, monthlyMinutes: 120);

        $this->assertLosesRace(
            fn() => $first->book('b1', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00')),
            fn() => $second->changeCompanyPlan('acme', 30),
        );

        self::assertSame(0, $first->usedMinutes('acme', '2026-09'));
    }

    public function test_direct_plan_changes_reject_concurrent_updates_without_a_manual_guard(): void
    {
        [$first, $second] = $this->drivers('stateStoreDirect');
        $this->given($first, monthlyMinutes: 120);

        $this->assertLosesRace(
            fn() => $first->changeCompanyPlan('acme', 30),
            fn() => $second->changeCompanyPlan('acme', 60),
        );

        $first->book('b1', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00'));
        self::assertSame(60, $first->usedMinutes('acme', '2026-09'));
    }

    public function test_state_store_weekly_booking_rejects_a_concurrent_conflict_without_saving_any_occurrence(): void
    {
        [$first, $second] = $this->drivers('stateStore');
        $this->given($first);
        $this->assertLosesRace(
            fn() => $first->bookWeekly('series', 'blue', 'ada', Slot::of('2026-09-08 10:00', '2026-09-08 11:00'), 3),
            fn() => $second->book('winner', 'blue', 'grace', Slot::of('2026-09-22 10:00', '2026-09-22 11:00')),
        );
        self::assertNull($first->bookingStatus('series#0'));
        self::assertNull($first->bookingStatus('series#1'));
        self::assertNull($first->bookingStatus('series#2'));
        self::assertSame(['winner'], $first->bookingsOnDay('blue', '2026-09-22'));
        self::assertSame(60, $first->usedMinutes('acme', '2026-09'));
    }

    public static function stateStoreFlavors(): iterable
    {
        yield 'state store' => ['stateStore'];
        yield 'state store direct' => ['stateStoreDirect'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stateStoreFlavors')]
    public function test_bulk_closure_reads_booking_values_once_and_replays_the_query_guard(string $flavor): void
    {
        $table = 'stateStore' === $flavor ? 'cw_ss_bookings' : 'cw_direct_bookings';
        $driver = $this->driver($flavor, self::getContainer());
        $this->given($driver);
        $driver->book('one', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00'));
        $driver->book('two', 'blue', 'grace', Slot::of('2026-09-10 12:00', '2026-09-10 13:00'));
        $driver->book('three', 'blue', 'ada', Slot::of('2026-09-10 14:00', '2026-09-10 15:00'));

        $trace = self::getContainer()->get('doctrine.debug_data_holder');
        $trace->reset();
        $driver->closeRoomForDay('blue', '2026-09-10');
        $reads = [];
        foreach ($trace->getData()['default'] as $query) {
            $sql = str_replace('"', '', $query['sql']);
            if (str_starts_with($sql, 'SELECT ') && str_contains($sql, ' FROM ' . $table . ' ')) {
                $reads[] = $sql;
            }
        }
        self::assertCount(3, $reads);
        self::assertSame($reads[0], $reads[2], 'The guarded ID query must be replayed at flush.');
        self::assertStringContainsString(' = ANY(?::text[])', $reads[1]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stateStoreFlavors')]
    public function test_bulk_closure_rejects_a_concurrent_booking_without_cancelling_existing_bookings(string $flavor): void
    {
        [$first, $second] = $this->drivers($flavor);
        $this->given($first);
        $first->book('existing', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00'));
        $first->book('second', 'blue', 'ada', Slot::of('2026-09-10 12:00', '2026-09-10 13:00'));
        $this->assertLosesRace(
            fn() => $first->closeRoomForDay('blue', '2026-09-10'),
            fn() => $second->book('winner', 'blue', 'grace', Slot::of('2026-09-10 14:00', '2026-09-10 15:00')),
        );
        self::assertSame('confirmed', $first->bookingStatus('existing'));
        self::assertSame('confirmed', $first->bookingStatus('second'));
        self::assertSame(['existing', 'second', 'winner'], $first->bookingsOnDay('blue', '2026-09-10'));
        self::assertSame(180, $first->usedMinutes('acme', '2026-09'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flavors')]
    public function test_unrelated_bookings_do_not_conflict(string $flavor): void
    {
        [$first, $second] = $this->drivers($flavor);
        $this->given($first);
        $first->registerCompany('globex', 'Globex', 600);
        $first->registerMember('hank', 'globex', 'hank@example.test');

        self::getContainer()
            ->get(UnitOfWork::class)
            ->run(function () use ($first, $second): void {
                $first->book('b1', 'blue', 'ada', Slot::of('2026-09-10 10:00', '2026-09-10 11:00'));
                $second->book('b2', 'red', 'hank', Slot::of('2026-09-10 10:00', '2026-09-10 11:00'));
            });

        self::assertSame(['b1'], $first->bookingsOnDay('blue', '2026-09-10'));
        self::assertSame(['b2'], $first->bookingsOnDay('red', '2026-09-10'));
    }

    public function test_a_racing_email_claim_rolls_back_the_losing_registration_without_journaling_email(): void
    {
        [$first, $second] = $this->drivers('eventSourced');
        $first->registerCompany('acme', 'Acme', 600);
        $this->assertLosesRace(
            fn() => $first->registerMember('m1', 'acme', 'Ada@Example.test'),
            fn() => $second->registerMember('m2', 'acme', 'ada@example.test'),
        );

        $events = self::getContainer()->get(EventStore::class)->load(StreamQuery::all())->await()->events;
        self::assertCount(2, $events);
        self::assertSame('m2', $events[1]->domainIds['member']);
        self::assertStringNotContainsString('@', serialize($events));
        $first->registerMember('m1', 'acme', 'another@example.test');
    }

    private function assertLosesRace(callable $loser, callable $winner): void
    {
        try {
            self::getContainer()
                ->get(UnitOfWork::class)
                ->run(function () use ($loser, $winner): void {
                    $loser();
                    $winner();
                });
        } catch (\Ultra\EventStore\Exception\ConcurrencyException|\Ultra\UnitOfWork\Exception\ConcurrencyException) {
            return;
        }

        self::fail('The first decision should have lost the race.');
    }

    private function given(BookingDriver $driver, int $monthlyMinutes = 600): void
    {
        $driver->registerCompany('acme', 'Acme', $monthlyMinutes);
        $driver->registerMember('ada', 'acme', 'ada@example.test');
        $driver->registerMember('grace', 'acme', 'grace@example.test');
        $driver->openRoom('blue', 'Blue room');
        $driver->openRoom('red', 'Red room');
    }

    /**
     * @return array{BookingDriver, BookingDriver}
     */
    private function drivers(string $flavor): array
    {
        $this->otherKernel = new Kernel('test', true);
        $this->otherKernel->boot();
        $other = $this->otherKernel->getContainer()->get('test.service_container');

        return [$this->driver($flavor, self::getContainer()), $this->driver($flavor, $other)];
    }

    private function driver(string $flavor, ContainerInterface $container): BookingDriver
    {
        if ('stateStoreDirect' === $flavor) {
            return new StateStoreDirectDriver(
                $container->get(DirectBookingService::class),
                $container->get(DirectBookingRepository::class),
                $container->get(StateStore::class),
            );
        }

        return 'eventSourced' === $flavor
            ? new EventSourcedDriver(
                $container->get(MediatorInterface::class),
                $container->get(EventSourcedStateStore::class),
            )
            : new StateStoreDriver(
                $container->get(MediatorInterface::class),
                $container->get(StateStore::class),
                $container->get(\App\Booking\StateStore\Repository\BookingRepository::class),
            );
    }
}
