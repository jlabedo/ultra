<?php

declare(strict_types=1);

namespace Ultra\Mediator_Example\OrderProcessing\Aspect;

use Ultra\Mediator_Example\OrderProcessing\Domain\PlaceOrder;
use Ultra\Mediator_Example\OrderProcessing\Infrastructure\TransactionManager;
use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\ProceedResult;

final class TransactionAspect
{
    public function __construct(
        private readonly TransactionManager $tx,
    ) {}

    #[Around(static function (HandlerMatchContext $ctx): ?MatchResult {
        return PlaceOrder::class === $ctx->messageClass() ? MatchResult::apply() : null;
    })]
    public function wrap(callable $proceed, object $message, MessageContext $context): ProceedResult
    {
        $this->tx->begin();

        try {
            $result = $proceed();
            $this->tx->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->tx->rollback();

            throw $e;
        }
    }
}
