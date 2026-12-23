<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * Flush enqueues and cancellations in call order inside the surrounding transaction.
 */
final class AsyncQueueUnitOfWork implements AsyncMessageSender, UnitOfWorkParticipant
{
    /**
     * A string cancels the given schedule key.
     * @var list<string|array{envelope: AsyncEnvelope, options: AsyncEnqueueOptions}>
     */
    private array $pending = [];

    public function __construct(
        private readonly AsyncMessageSender $inner,
    ) {}

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $options ??= new AsyncEnqueueOptions();
        $messageId = $options->messageId ?? AsyncMessageId::generate();

        $this->pending[] = [
            'envelope' => $envelope,
            'options' => new AsyncEnqueueOptions(
                messageId: $messageId,
                delay: $options->delay,
                availableAt: $options->availableAt,
                key: $options->key,
                replace: $options->replace,
            ),
        ];

        return $messageId;
    }

    public function cancel(string $key): void
    {
        if ('' === $key) {
            throw new \InvalidArgumentException('Async cancellation requires a non-empty key.');
        }
        $this->pending[] = $key;
    }

    public function flush(): void
    {
        foreach ($this->pending as $pending) {
            if (is_string($pending)) {
                $this->inner->cancel($pending);
                continue;
            }
            $this->inner->enqueue($pending['envelope'], $pending['options']);
        }

        $this->pending = [];
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->pending;
    }

    public function clear(): void
    {
        $this->pending = [];
    }

    public function pendingCount(): int
    {
        return count($this->pending);
    }
}
