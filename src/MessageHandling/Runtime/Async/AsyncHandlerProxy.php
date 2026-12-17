<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\MessageHandling\Handler\MessageHandlerInterface;
use Ultra\MessageHandling\MessageContext;

/** Enqueues the declared route in place of executing the handler inline. */
final readonly class AsyncHandlerProxy implements MessageHandlerInterface
{
    public function __construct(
        private AsyncMessageSender $sender,
        private string $route,
    ) {}

    public function __invoke(object $message, MessageContext $context): mixed
    {
        $dispatch = AsyncDispatch::fromContext($context);

        $this->sender->enqueue(
            new AsyncEnvelope(
                $message,
                $context->propagated(),
                AsyncHeaders::empty()->with(AsyncHeaderNames::ROUTE, $this->route),
            ),
            $dispatch instanceof AsyncDispatch ? AsyncEnqueueOptions::fromDispatch($dispatch) : null,
        );

        return null;
    }
}
