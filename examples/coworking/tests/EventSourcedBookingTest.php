<?php

declare(strict_types=1);

namespace App\Tests;

use App\Booking\EventSourced\State\EmailRegistrationState;
use App\Tests\Driver\BookingDriver;
use App\Tests\Driver\EventSourcedDriver;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\StateStore\StateStore;
use Ultra\UnitOfWork\UnitOfWork;

/**
 * @internal
 */
final class EventSourcedBookingTest extends BookingScenarioTestCase
{
    protected function driver(): BookingDriver
    {
        return new EventSourcedDriver(
            self::getContainer()->get(MediatorInterface::class),
            self::getContainer()->get(EventSourcedStateStore::class),
        );
    }

    public function test_releasing_an_email_allows_reuse_without_rewriting_history(): void
    {
        $driver = $this->driver();
        $driver->registerCompany('acme', 'Acme', 600);
        $driver->registerMember('m1', 'acme', 'Ada@Example.test');
        $email = 'ada@example.test';
        $states = self::getContainer()->get(StateStore::class);
        $events = self::getContainer()->get(EventStore::class);
        $before = $events->load(StreamQuery::all())->await();

        self::getContainer()
            ->get(UnitOfWork::class)
            ->run(static function () use ($states, $email): void {
                self::assertSame('m1', $states->observe(EmailRegistrationState::class, $email)->await()->memberId);
                $states->delete(EmailRegistrationState::class, $email);
            });
        self::assertNull($states->load(EmailRegistrationState::class, $email)->await());
        // Deleting the claim advances the PostgreSQL snapshot even when the journal is unchanged.
        $after = $events->load(StreamQuery::all())->await();
        self::assertEquals($before->events, $after->events);
        self::assertSame($before->sequences, $after->sequences);
        self::assertSame($before->transactionIds, $after->transactionIds);
        self::assertFalse($after->hasMore);

        $driver->registerMember('m2', 'acme', $email);
        self::assertSame('m2', $states->load(EmailRegistrationState::class, $email)->await()->memberId);
    }
}
