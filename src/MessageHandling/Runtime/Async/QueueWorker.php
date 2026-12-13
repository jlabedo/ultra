<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Psr\Container\ContainerInterface;
use Ultra\MessageHandling\Handler\MessageHandlerInterface;
use Ultra\Time\Duration;
use Ultra\UnitOfWork\UnitOfWork;

/** Reserves, dispatches and acknowledges a delivery on its originating queue. */
final readonly class QueueWorker
{
    /** @param ?list<string> $queueNames Registered names, when known by the application. */
    public function __construct(
        private AsyncMessageReceiver $receiver,
        private ContainerInterface $container,
        private UnitOfWork $unitOfWork,
        private ?array $queueNames = null,
    ) {}

    /**
     * Process one delivery from the queue.
     *
     * @return bool true if a delivery was processed, false if queue was empty
     */
    public function processOne(string ...$queues): bool
    {
        return $this->deliver($this->selection($queues));
    }

    public function drain(string ...$queues): int
    {
        return $this->drainFor(null, ...$queues);
    }

    /** Check elapsed time before each reservation. An in-flight delivery runs to completion. */
    public function drainFor(?Duration $budget, string ...$queues): int
    {
        if (null !== $budget && $budget->inMicroseconds() < 0) {
            throw new \InvalidArgumentException('The time limit must be non-negative.');
        }
        $deadline = null === $budget ? null : (hrtime(true) / 1e9) + $budget->inSecondsFloat();
        $names = $this->selection($queues);
        $count = 0;
        while ((null === $deadline || (hrtime(true) / 1e9) < $deadline) && $this->deliver($names)) {
            ++$count;
        }
        return $count;
    }

    /** @param array<array-key, string> $queues
     * @return list<string>
     */
    private function selection(array $queues): array
    {
        if (null !== $this->queueNames) {
            foreach ($queues as $name) {
                if (!in_array($name, $this->queueNames, true)) {
                    throw new \InvalidArgumentException(sprintf('Unknown queue "%s".', $name));
                }
            }
        }
        return array_values(array_unique($queues));
    }

    /** @param list<string> $queues */
    private function deliver(array $queues): bool
    {
        $delivery = $this->receiver->reserve(queues: $queues);
        if (null === $delivery) {
            return false;
        }

        try {
            $envelope = $delivery->envelope;
            $route = $envelope->headers->getString(AsyncHeaderNames::ROUTE);
            if (null === $route || '' === $route) {
                throw new \LogicException(sprintf(
                    'Async delivery "%s" is missing the "%s" route header.',
                    $delivery->messageId->value,
                    AsyncHeaderNames::ROUTE,
                ));
            }

            /** @var MessageHandlerInterface $handler */
            $handler = $this->container->get($route);

            // The handler must not flush before its acknowledgement has been buffered.
            $this->unitOfWork->run(function () use ($handler, $envelope, $delivery): void {
                $handler->__invoke($envelope->message, $envelope->messageContext);
                if ($this->unitOfWork->isRollbackOnly()) {
                    throw new \LogicException('Cannot acknowledge a delivery marked rollback-only.');
                }
                $this->receiver->acknowledge($delivery);
            });
        } catch (\Throwable $e) {
            $this->receiver->release($delivery, reason: $e);

            throw $e;
        }

        return true;
    }
}
