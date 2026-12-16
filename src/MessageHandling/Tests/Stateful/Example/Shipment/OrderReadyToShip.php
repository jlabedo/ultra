<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\Events\Attribute\Event;

#[Event('order.ready_to_ship')]
final readonly class OrderReadyToShip
{
    public function __construct(
        public string $orderId,
    ) {}
}
