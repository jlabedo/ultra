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
final readonly class StateStoreReadAspect
{
    public function __construct(
        private StoredStates $states,
    ) {}

    /**
     * @param Plan $config
     * @param callable(...): \Ultra\MessageHandling\ProceedResult $proceed
     */
    #[Around(static function (HandlerMatchContext $ctx, array $scopes = []): ?MatchResult {
        if ([] === $ctx->method()->getAttributes(StateReader::class)) {
            return null;
        }

        $plan = StoredStates::bindings($ctx, $scopes);

        return null === $plan ? null : MatchResult::apply($plan, array_column($plan['bindings'], 'index'));
    })]
    public function around(callable $proceed, object $message, MessageContext $context, array $config): ProceedResult
    {
        return $proceed(provided: $this->states->load($config, $message, observe: false));
    }
}
