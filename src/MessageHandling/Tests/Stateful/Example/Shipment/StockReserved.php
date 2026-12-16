<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\Events\Attribute\Event;

#[Event('stock.reserved')]
final readonly class StockReserved
{
    public function __construct(
        public string $orderId,
    ) {}
}
