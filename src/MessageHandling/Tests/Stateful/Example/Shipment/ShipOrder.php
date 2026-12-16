<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\Mapper\Attribute\Normalizable;

#[Normalizable]
final readonly class ShipOrder
{
    public function __construct(
        public string $orderId,
    ) {}
}
