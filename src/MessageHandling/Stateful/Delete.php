<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

/**
 * Return from a decision to delete a mapped state and its declared collections.
 *
 * @template TState of object
 */
final readonly class Delete
{
    /** @param TState $state */
    public function __construct(
        public object $state,
    ) {}
}
