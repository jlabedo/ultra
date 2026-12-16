<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Testing;

use Ultra\Events\EventRegistryInterface;
use Ultra\EventStore\EventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StateStore\StateStore;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\UnitOfWork\UnitOfWork;

/** Exercise the application's compiled buses and inspect the effects of each completed step. */
final readonly class DecisionScenario
{
    private ?DecisionHistory $history;

    public function __construct(
        private UnitOfWork $work,
        private MediatorInterface $mediator,
        private EventBusInterface $eventBus,
        private ?StateStore $states = null,
        private ?InMemoryQueue $queue = null,
        private ?QueueWorker $worker = null,
        private ?ClockInterface $clock = null,
        ?EventStore $events = null,
        ?EventRegistryInterface $registry = null,
        ?UltraNormalizer $normalizer = null,
    ) {
        $this->history =
            null !== $events && null !== $registry && null !== $normalizer
                ? new DecisionHistory($events, $registry, $normalizer, $clock)
                : null;
    }

    public function givenStates(object ...$states): self
    {
        $store = $this->states ?? throw new \LogicException('Seeding decision states requires a StateStore.');
        $this->requireIdleWork();
        $this->work->run(static function () use ($states, $store): void {
            foreach ($states as $state) {
                $store->save($state);
            }
        });

        return $this;
    }

    /** Append history without publishing it to subscribers. */
    public function givenEvents(object ...$events): self
    {
        $history = $this->history ?? throw new \LogicException(DecisionHistory::REQUIREMENTS);
        $this->requireIdleWork();
        $this->work->run(static fn() => $history->append(array_values($events)));

        return $this;
    }

    /** @param array<array-key, mixed>|MessageContext $context */
    public function whenSent(object $command, array|MessageContext $context = []): DecisionStep
    {
        return $this->observe(fn() => $this->work->run(fn() => $this->mediator->send($command, $context)));
    }

    /** @param array<array-key, mixed>|MessageContext $context */
    public function whenPublished(object $event, array|MessageContext $context = []): DecisionStep
    {
        return $this->observe(fn() => $this->work->run(fn() => $this->eventBus->publish($event, $context)));
    }

    /** Each delivery and its acknowledgement run in the worker's own unit of work. */
    public function whenDrained(?Duration $after = null): DecisionStep
    {
        $worker = $this->worker ?? throw new \LogicException('Draining deliveries requires a QueueWorker.');

        return $this->observe(function () use ($worker, $after): int {
            if (null !== $after) {
                if (!$this->clock instanceof StatickClock) {
                    throw new \LogicException('Advancing time requires a shared StatickClock.');
                }
                if ($after->inMicroseconds() < 0) {
                    throw new \InvalidArgumentException('Cannot move the scenario clock backwards.');
                }
                $this->clock->sleep($after);
            }

            return $worker->drain();
        });
    }

    private function observe(callable $action): DecisionStep
    {
        $this->requireIdleWork();
        $checkpoint = $this->history?->checkpoint();
        $pending = $this->queue?->pendingEnvelopes() ?? [];
        $result = null;
        $rejection = null;
        try {
            $result = $action();
        } catch (InvariantViolation $failure) {
            $rejection = $failure;
        }

        return new DecisionStep(
            $result,
            $rejection,
            $this->states,
            null === $checkpoint ? null : $this->history->since($checkpoint),
            null === $this->queue
                ? null
                : array_column(array_diff_key($this->queue->pendingEnvelopes(), $pending), 'message'),
        );
    }

    private function requireIdleWork(): void
    {
        if ($this->work->isActive() || $this->work->hasPendingChanges()) {
            throw new \LogicException('Start each decision scenario step with an idle unit of work.');
        }
    }
}
