<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

/**
 * Return from a decision to send the command after preparing its state and events.
 *
 * @template TCommand of object
 */
final readonly class Send
{
    /** @param TCommand $command */
    public function __construct(
        public object $command,
    ) {}
}
