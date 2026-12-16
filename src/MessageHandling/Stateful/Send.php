<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\MessageHandling\MessageContext;

/**
 * Return from a decision to send the command after preparing its state and events.
 *
 * @template TCommand of object
 */
final readonly class Send
{
    public MessageContext $context;

    /**
     * @param TCommand $command
     * @param array<array-key, mixed>|MessageContext $context Overrides for this command's child context.
     */
    public function __construct(
        public object $command,
        array|MessageContext $context = [],
    ) {
        $this->context = MessageContext::coerce($context);
    }
}
