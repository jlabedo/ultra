<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\MessageHandling\Attribute\EventHandler;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\StatefulMessageHandling\Send;

final class ShipmentSaga
{
    /** @return list<ShipmentProgress|Send<ShipOrder>> */
    #[EventHandler]
    #[DecisionHandler]
    public function onPaymentReceived(
        PaymentReceived $event,
        #[BindTo('orderReference')]
        ?ShipmentProgress $progress,
    ): array {
        if ($progress?->paid) {
            return [];
        }

        return $this->advance(
            new ShipmentProgress($event->orderReference, paid: true, stockReserved: $progress?->stockReserved ?? false),
        );
    }

    /** @return list<ShipmentProgress|Send<ShipOrder>> */
    #[EventHandler]
    #[DecisionHandler]
    public function onStockReserved(StockReserved $event, ?ShipmentProgress $progress): array
    {
        if ($progress?->stockReserved) {
            return [];
        }

        return $this->advance(
            new ShipmentProgress($event->orderId, paid: $progress?->paid ?? false, stockReserved: true),
        );
    }

    /** @return non-empty-list<ShipmentProgress|Send<ShipOrder>> */
    private function advance(ShipmentProgress $next): array
    {
        return $next->paid && $next->stockReserved ? [$next, new Send(new ShipOrder($next->orderId))] : [$next];
    }
}
