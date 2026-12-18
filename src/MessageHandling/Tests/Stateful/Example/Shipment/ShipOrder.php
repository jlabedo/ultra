<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\Mapper\Attribute\Normalizable;
use Ultra\Messages\Attribute\Command;

#[Command('shipment.ship-order')]
#[Normalizable]
final readonly class ShipOrder
{
    public function __construct(
        public string $orderId,
    ) {}
}
