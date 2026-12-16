<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\Events\Attribute\Event;

#[Event('payment.received')]
final readonly class PaymentReceived
{
    public function __construct(
        public string $orderReference,
    ) {}
}
