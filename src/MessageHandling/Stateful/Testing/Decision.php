<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Testing;

use Ultra\StatefulMessageHandling\Exception\InvariantViolation;

/** Invoke one decision directly with the states and dependencies supplied by the test. */
final readonly class Decision
{
    /** @param array<array-key, mixed> $arguments */
    private function __construct(
        private array $arguments,
    ) {}

    public static function given(mixed ...$arguments): self
    {
        return new self($arguments);
    }

    /** Pass the message first for a separate handler. A self-handler already owns its message. */
    public function when(callable $handler, ?object $message = null): DecisionAssertions
    {
        try {
            $result = null === $message ? $handler(...$this->arguments) : $handler($message, ...$this->arguments);
        } catch (InvariantViolation $rejection) {
            return new DecisionAssertions($rejection);
        }

        return new DecisionAssertions(match (true) {
            null === $result => [],
            is_array($result) => array_values($result),
            default => [$result],
        });
    }
}
