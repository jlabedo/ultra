<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Send;
use Ultra\Time\Duration;

final class ShipmentSaga
{
    /** @return list<ShipmentProgress|ShipOrder> */
    #[Decision]
    public function onPaymentReceived(
        PaymentReceived $event,
        #[BindTo('orderReference')]
        ?ShipmentProgress $progress,
    ): array {
        if ($progress?->paid || $progress?->expired) {
            return [];
        }

        $next = new ShipmentProgress(
            $event->orderReference,
            paid: true,
            stockReserved: $progress?->stockReserved ?? false,
        );

        return $next->stockReserved ? [$next, new ShipOrder($next->orderId)] : [$next];
    }

    /** @return list<ShipmentProgress|ShipOrder|Send<ExpireReservation>> */
    #[Decision]
    public function onStockReserved(StockReserved $event, ?ShipmentProgress $progress): array
    {
        if ($progress?->stockReserved || $progress?->expired) {
            return [];
        }

        $next = new ShipmentProgress($event->orderId, paid: $progress?->paid ?? false, stockReserved: true);

        return [
            $next,
            $next->paid
                ? new ShipOrder($next->orderId)
                : new Send(
                    new ExpireReservation($next->orderId),
                    AsyncDispatch::delayedBy(Duration::minutes(30))->asContext(),
                ),
        ];
    }

    #[Asynchronous('shipment.expire-reservation')]
    #[Decision]
    public function expire(ExpireReservation $command, ShipmentProgress $progress): ?ShipmentProgress
    {
        if ($progress->paid || !$progress->stockReserved) {
            return null;
        }

        return new ShipmentProgress($command->orderId, paid: false, stockReserved: false, expired: true);
    }
}
