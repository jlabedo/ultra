<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\SystemClock;

/**
 * @implements DeadLetterQueue<AsyncEnvelope>
 * @phpstan-type QueueState array{
 *     messages: array<array-key, array{
 *         envelope: AsyncEnvelope,
 *         queue: string,
 *         policy: AsyncRetryPolicy,
 *         availableAt: Instant,
 *         leaseId: null|string,
 *         leasedUntil: null|Instant,
 *         attempts: int
 *     }>,
 *     idsByKey: array<string, array<array-key, AsyncMessageId>>,
 *     keysById: array<array-key, array<array-key, bool>>,
 *     deadLetters: array<array-key, array{queue: string, policy: AsyncRetryPolicy, letter: DeadLetter<AsyncEnvelope>}>
 * }
 */
final class InMemoryQueue implements
    AsyncMessageSender,
    ScheduledMessageCanceller,
    AsyncMessageReceiver,
    DeadLetterQueue
{
    /** @var InMemoryArray<QueueState> */
    private readonly InMemoryArray $state;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly AsyncRetryPolicy $retryPolicy = new AsyncRetryPolicy(),
        ?InMemoryStorage $storage = null,
        private readonly string $name = 'default',
    ) {
        /** @var QueueState $values */
        $values = ['messages' => [], 'idsByKey' => [], 'keysById' => [], 'deadLetters' => []];
        $this->state = $storage?->array(self::class, $values) ?? new InMemoryArray($values);
    }

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $options ??= new AsyncEnqueueOptions();
        $messageId = $options->messageId ?? AsyncMessageId::generate();
        if (isset($this->state->values['deadLetters'][$messageId->value])) {
            throw new \InvalidArgumentException(sprintf('Async message "%s" is quarantined.', $messageId->value));
        }

        $now = $this->clock->instant();
        $availableAt =
            $options->availableAt ?? ($options->delay instanceof Duration ? $now->add($options->delay) : $now);

        $existing = $this->state->values['messages'][$messageId->value] ?? null;
        if (null !== $existing && $existing['queue'] !== $this->name) {
            throw new \InvalidArgumentException('Message ID belongs to another queue.');
        }
        if (null !== $options->key) {
            if ($options->replace) {
                $this->cancel($options->key);
            }
            $key = serialize([$this->name, $options->key]);
            $this->state->values['idsByKey'][$key][$messageId->value] = $messageId;
            $this->state->values['keysById'][$messageId->value][$key] = true;
        }

        $this->storeMessage($messageId, $envelope, $availableAt, $this->retryPolicy);

        return $messageId;
    }

    public function cancel(string $key): void
    {
        if ('' === $key) {
            throw new \InvalidArgumentException('Async cancellation requires a non-empty key.');
        }
        $index = serialize([$this->name, $key]);
        foreach ($this->state->values['idsByKey'][$index] ?? [] as $messageId) {
            unset($this->state->values['messages'][$messageId->value]);
            $this->removeKeysFor($messageId);
        }
    }

    /** @param list<string> $queues Empty selects all queues in this store. */
    public function reserve(Duration $leaseDuration = new Duration(seconds: 30), array $queues = []): ?AsyncDelivery
    {
        $now = $this->clock->instant();

        $selected = null;
        foreach ($this->state->values['messages'] as $id => $message) {
            if (
                [] !== $queues && !in_array($message['queue'], $queues, true)
                || $message['availableAt']->isAfter($now)
            ) {
                continue;
            }

            if (
                null !== $message['leaseId']
                && null !== $message['leasedUntil']
                && !$message['leasedUntil']->isBefore($now)
            ) {
                continue;
            }

            if ($message['attempts'] >= $message['policy']->maxAttempts) {
                $this->quarantine(
                    new DeadLetter(
                        new AsyncMessageId((string) $id),
                        $message['envelope'],
                        $message['attempts'],
                        $now,
                        null,
                        'Delivery lease expired after its final attempt.',
                    ),
                );

                continue;
            }

            // End iteration before writing the lease to avoid copying the entire queue.
            $selected = $id;
            break;
        }

        if (null === $selected) {
            return null;
        }

        $message = $this->state->values['messages'][$selected];
        $leaseId = bin2hex(random_bytes(16));
        $leasedUntil = $now->add($leaseDuration);
        ++$message['attempts'];

        $this->state->values['messages'][$selected] = [
            ...$message,
            'leaseId' => $leaseId,
            'leasedUntil' => $leasedUntil,
        ];

        return new AsyncDelivery(
            new AsyncMessageId((string) $selected),
            $message['envelope'],
            $leaseId,
            $message['attempts'],
            $leasedUntil,
            $message['queue'],
        );
    }

    public function acknowledge(AsyncDelivery $delivery): void
    {
        $message = $this->state->values['messages'][$delivery->messageId->value] ?? null;
        if (
            null === $message
            || $message['queue'] !== $delivery->queueName
            || $message['leaseId'] !== $delivery->leaseId
        ) {
            return;
        }

        unset($this->state->values['messages'][$delivery->messageId->value]);
        $this->removeKeysFor($delivery->messageId);
    }

    public function release(AsyncDelivery $delivery, ?Duration $delay = null, ?\Throwable $reason = null): void
    {
        $message = $this->state->values['messages'][$delivery->messageId->value] ?? null;
        if (
            null === $message
            || $message['queue'] !== $delivery->queueName
            || $message['leaseId'] !== $delivery->leaseId
        ) {
            return;
        }

        $now = $this->clock->instant();
        if ($message['attempts'] >= $message['policy']->maxAttempts) {
            $this->quarantine(
                new DeadLetter(
                    $delivery->messageId,
                    $message['envelope'],
                    $message['attempts'],
                    $now,
                    null === $reason ? null : $reason::class,
                    $reason?->getMessage() ?? 'Delivery was released after its final attempt.',
                ),
            );

            return;
        }

        if (null !== $reason) {
            $delay ??= $message['policy']->retryDelay;
        }
        $this->state->values['messages'][$delivery->messageId->value] = [
            ...$message,
            'availableAt' => $delay instanceof Duration ? $now->add($delay) : $now,
            'leaseId' => null,
            'leasedUntil' => null,
        ];
    }

    public function renew(AsyncDelivery $delivery, Duration $leaseDuration = new Duration(seconds: 30)): void
    {
        $message = $this->state->values['messages'][$delivery->messageId->value] ?? null;
        if (
            null === $message
            || $message['queue'] !== $delivery->queueName
            || $message['leaseId'] !== $delivery->leaseId
        ) {
            return;
        }

        $this->state->values['messages'][$delivery->messageId->value] = [
            ...$message,
            'leasedUntil' => $this->clock->instant()->add($leaseDuration),
        ];
    }

    public function isEmpty(): bool
    {
        return 0 === $this->count();
    }

    public function count(): int
    {
        return count(array_filter($this->state->values['messages'], fn(array $m) => $m['queue'] === $this->name));
    }

    /**
     * Inspect this queue in enqueue order without reserving or releasing any delivery.
     * Includes delayed and leased messages.
     *
     * @return array<array-key, AsyncEnvelope> Indexed by message ID.
     */
    public function pendingEnvelopes(): array
    {
        $envelopes = [];
        foreach ($this->state->values['messages'] as $id => $entry) {
            if ($entry['queue'] !== $this->name) {
                continue;
            }
            $envelopes[$id] = $entry['envelope'];
        }

        return $envelopes;
    }

    public function countFailed(): int
    {
        return count(array_filter($this->state->values['deadLetters'], fn(array $d) => $d['queue'] === $this->name));
    }

    /** @return list<DeadLetter<AsyncEnvelope>> */
    public function listFailed(int $limit = 100, ?DeadLetterCursor $after = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Dead letter limit must be positive.');
        }

        $letters = [];
        foreach ($this->state->values['deadLetters'] as $entry) {
            $letter = $entry['letter'];
            if ($entry['queue'] === $this->name && (null === $after || $letter->cursor()->compareTo($after) > 0)) {
                $letters[] = $letter;
            }
        }
        usort($letters, static fn(DeadLetter $a, DeadLetter $b): int => $a->cursor()->compareTo($b->cursor()));

        return array_slice($letters, 0, $limit);
    }

    /** @return DeadLetter<AsyncEnvelope>|null */
    public function inspectFailed(AsyncMessageId $messageId): ?DeadLetter
    {
        $entry = $this->state->values['deadLetters'][$messageId->value] ?? null;
        return null !== $entry && $entry['queue'] === $this->name ? $entry['letter'] : null;
    }

    public function replayFailed(AsyncMessageId $messageId): bool
    {
        $entry = $this->state->values['deadLetters'][$messageId->value] ?? null;
        if (null === $entry || $entry['queue'] !== $this->name) {
            return false;
        }

        $this->storeMessage($messageId, $entry['letter']->envelope, $this->clock->instant(), $entry['policy']);
        unset($this->state->values['deadLetters'][$messageId->value]);

        return true;
    }

    public function discardFailed(AsyncMessageId $messageId): bool
    {
        if (null === $this->inspectFailed($messageId)) {
            return false;
        }
        unset($this->state->values['deadLetters'][$messageId->value]);

        return true;
    }

    public function purgeFailedBefore(Instant $before, int $limit = 1000): int
    {
        $deleted = 0;
        foreach ($this->listFailed($limit) as $letter) {
            if ($letter->failedAt >= $before) {
                break;
            }
            unset($this->state->values['deadLetters'][$letter->messageId->value]);
            ++$deleted;
        }

        return $deleted;
    }

    private function storeMessage(
        AsyncMessageId $messageId,
        AsyncEnvelope $envelope,
        Instant $availableAt,
        AsyncRetryPolicy $policy,
    ): void {
        $this->state->values['messages'][$messageId->value] = [
            'envelope' => $envelope,
            'queue' => $this->name,
            'policy' => $policy,
            'availableAt' => $availableAt,
            'leaseId' => null,
            'leasedUntil' => null,
            'attempts' => 0,
        ];
    }

    /** @param DeadLetter<AsyncEnvelope> $deadLetter */
    private function quarantine(DeadLetter $deadLetter): void
    {
        $messageId = $deadLetter->messageId;
        $message = $this->state->values['messages'][$messageId->value];
        $this->state->values['deadLetters'][$messageId->value] = [
            'queue' => $message['queue'],
            'policy' => $message['policy'],
            'letter' => $deadLetter,
        ];
        unset($this->state->values['messages'][$messageId->value]);
        $this->removeKeysFor($messageId);
    }

    private function removeKeysFor(AsyncMessageId $messageId): void
    {
        foreach ($this->state->values['keysById'][$messageId->value] ?? [] as $key => $_) {
            unset($this->state->values['idsByKey'][$key][$messageId->value]);
            if ([] === $this->state->values['idsByKey'][$key]) {
                unset($this->state->values['idsByKey'][$key]);
            }
        }
        unset($this->state->values['keysById'][$messageId->value]);
    }
}
