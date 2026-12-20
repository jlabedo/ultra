<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\ProceedResult;
use Ultra\StatefulMessageHandling\Attribute\StateReader;

/** @phpstan-import-type Plan from StateBindings */
final readonly class StateReaderAspect
{
    public function __construct(
        private ?StoredStates $storedStates,
        private ?EventSourcedDecisionStates $eventSourcedStates,
    ) {}

    /**
     * @param array{eventSourced: ?Plan, stored: ?Plan} $config
     * @param callable(mixed ...): ProceedResult $proceed
     */
    #[Around(static function (HandlerMatchContext $ctx, array $config = []): ?MatchResult {
        if ([] === $ctx->method()->getAttributes(StateReader::class)) {
            return null;
        }

        $match = StateBindings::matchHandler($ctx, $config);

        return [] === $match->provides ? null : $match;
    })]
    public function around(callable $proceed, object $message, MessageContext $context, array $config): ProceedResult
    {
        [$states] = StateBindings::load(
            $config,
            $message,
            $this->eventSourcedStates,
            $this->storedStates,
            observe: false,
        );

        return $proceed(provided: $states);
    }
}
