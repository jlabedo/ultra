<?php

declare(strict_types=1);

namespace Ultra\Mediator_Example\OrderProcessing\Domain;

use Ultra\Messages\Attribute\Command;

#[Command]
final readonly class PlaceOrder
{
    public function __construct(
        public string $orderId,
        public int $amount,
        public string $userId,
    ) {}
}
