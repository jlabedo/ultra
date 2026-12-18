<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

#[State(tableId: 'shipment_progress')]
final readonly class ShipmentProgress
{
    public function __construct(
        #[StateId]
        public string $orderId,
        public bool $paid,
        public bool $stockReserved,
        public bool $expired = false,
    ) {}
}
