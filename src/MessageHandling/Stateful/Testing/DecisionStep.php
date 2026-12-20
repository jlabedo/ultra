<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Testing;

use PHPUnit\Framework\Assert;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StateStore\StateStore;

final class DecisionStep
{
    private bool $rejectionChecked = false;

    /**
     * @internal Returned by DecisionScenario.
     * @param list<object>|null $appended
     * @param list<object>|null $queued
     */
    public function __construct(
        private readonly mixed $result,
        private readonly ?InvariantViolation $rejection,
        private readonly ?StateStore $states,
        private readonly ?array $appended,
        private readonly ?array $queued,
    ) {}

    public function thenReturned(mixed $expected): self
    {
        if (null !== $this->rejection) {
            Assert::fail('The decision was rejected. ' . $this->rejection->getMessage());
        }
        if (is_object($expected) || is_array($expected)) {
            Assert::assertEquals($expected, $this->result, 'Unexpected return value.');
        } else {
            Assert::assertSame($expected, $this->result, 'Unexpected return value.');
        }
        return $this;
    }

    public function thenViolates(string $code, string ...$otherCodes): self
    {
        new DecisionAssertions($this->rejection ?? [])->thenViolates($code, ...$otherCodes);
        $this->rejectionChecked = true;
        return $this;
    }

    public function thenState(int|string|object $id, object $expected): self
    {
        Assert::assertEquals(
            $expected,
            $this->stateStore()->load($expected::class, $id)->await(),
            'Unexpected stored state.',
        );
        return $this;
    }

    /** @param class-string $stateClass */
    public function thenMissing(string $stateClass, int|string|object $id): self
    {
        Assert::assertNull($this->stateStore()->load($stateClass, $id)->await(), 'Expected the state to be absent.');
        return $this;
    }

    public function thenAppended(object ...$events): self
    {
        $this->checkOutcome();
        $actual = $this->appended ?? throw new \LogicException(DecisionHistory::REQUIREMENTS);
        Assert::assertEquals(array_values($events), $actual, 'Unexpected events appended during this step.');
        return $this;
    }

    public function thenQueued(object ...$messages): self
    {
        $this->checkOutcome();
        $actual = $this->queued ?? throw new \LogicException('Inspecting queued messages requires an InMemoryQueue.');
        Assert::assertEquals(array_values($messages), $actual, 'Unexpected messages queued during this step.');
        return $this;
    }

    private function stateStore(): StateStore
    {
        $this->checkOutcome();
        return $this->states ?? throw new \LogicException('Inspecting decision states requires a StateStore.');
    }

    private function checkOutcome(): void
    {
        if (null !== $this->rejection && !$this->rejectionChecked) {
            Assert::fail('The decision was rejected. ' . $this->rejection->getMessage());
        }
    }
}
