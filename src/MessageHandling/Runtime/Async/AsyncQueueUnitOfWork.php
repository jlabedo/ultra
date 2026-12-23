<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * Flush enqueues and cancellations in call order inside the surrounding transaction.
 */
class AsyncQueueUnitOfWork implements AsyncMessageSender, UnitOfWorkParticipant
{
    /** @var list<string|array{envelope: AsyncEnvelope, options: AsyncEnqueueOptions}> */
    protected array $pending = [];

    public function __construct(
        private readonly AsyncMessageSender $inner,
    ) {}

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $options ??= new AsyncEnqueueOptions();
        $messageId = $options->messageId ?? AsyncMessageId::generate();

        $options = new AsyncEnqueueOptions(
            messageId: $messageId,
            delay: $options->delay,
            availableAt: $options->availableAt,
            key: $options->key,
            replace: $options->replace,
        );
        $this->pending[] = ['envelope' => $envelope, 'options' => $options];

        return $messageId;
    }

    public function flush(): void
    {
        if (count($this->pending) > 1 && $this->inner instanceof ScheduledMessageBatch) {
            $this->inner->writeBatch($this->pending);
        } else {
            foreach ($this->pending as $operation) {
                if (is_string($operation)) {
                    assert(
                        $this->inner instanceof ScheduledMessageCanceller,
                        'Only a scheduled queue can buffer cancellation.',
                    );
                    $this->inner->cancel($operation);
                } else {
                    $this->inner->enqueue($operation['envelope'], $operation['options']);
                }
            }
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
