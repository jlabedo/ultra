<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Driver\BookingDriver;
use App\Tests\Driver\EventSourcedDriver;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\MessageHandling\MediatorInterface;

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
}
