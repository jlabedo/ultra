<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Testing;

use PHPUnit\Framework\Assert;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;

final readonly class DecisionAssertions
{
    /**
     * @internal Use Decision::given(...)->when(...) to exercise a decision.
     * @param list<mixed>|InvariantViolation $outcome
     */
    public function __construct(
        private array|InvariantViolation $outcome,
    ) {}

    /** Compare every returned value in order, including the context of each Send. */
    public function then(mixed ...$expected): void
    {
        if ($this->outcome instanceof InvariantViolation) {
            Assert::fail('The decision was rejected. ' . $this->outcome->getMessage());
        }

        Assert::assertEquals(array_values($expected), $this->outcome, 'Unexpected decision effects.');
    }

    public function thenNothing(): void
    {
        $this->then();
    }

    /** Match all violation codes in order, independently of their messages. */
    public function thenViolates(string $code, string ...$otherCodes): void
    {
        $expected = [$code, ...array_values($otherCodes)];
        if (!$this->outcome instanceof InvariantViolation) {
            Assert::fail(sprintf('Expected violations [%s] but the decision succeeded.', implode(', ', $expected)));
        }

        Assert::assertSame(
            $expected,
            array_column($this->outcome->violations, 'code'),
            'Unexpected decision violations.',
        );
    }
}
