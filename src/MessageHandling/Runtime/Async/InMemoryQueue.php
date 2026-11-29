<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Async;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Time\ClockInterface;
use Ultra\Time\DatePoint;
use Ultra\Time\Duration;
use Ultra\Time\SystemClock;

/**
 * @implements DeadLetterQueue<AsyncEnvelope>
 * @phpstan-type QueueState array{
 *     messages: array<array-key, array{
 *         envelope: AsyncEnvelope,
 *         availableAt: DatePoint,
 *         leaseId: null|string,
 *         leasedUntil: null|DatePoint,
 *         attempts: int
 *     }>,
 *     idsByKey: array<array-key, AsyncMessageId>,
 *     keysById: array<array-key, array<array-key, bool>>,
 *     deadLetters: array<array-key, DeadLetter<AsyncEnvelope>>
 * }
 */
final class InMemoryQueue implements AsyncMessageSender, AsyncMessageReceiver, DeadLetterQueue
{
    /** @var InMemoryArray<QueueState> */
    private readonly InMemoryArray $state;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly AsyncRetryPolicy $retryPolicy = new AsyncRetryPolicy(),
        ?InMemoryStorage $storage = null,
        string $name = 'default',
    ) {
        /** @var QueueState $values */
        $values = ['messages' => [], 'idsByKey' => [], 'keysById' => [], 'deadLetters' => []];
        $this->state = $storage?->array(self::class . ':' . $name, $values) ?? new InMemoryArray($values);
    }

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $options ??= new AsyncEnqueueOptions();
        $messageId = $options->messageId ?? AsyncMessageId::generate();
        if (isset($this->state->values['deadLetters'][$messageId->value])) {
            throw new \InvalidArgumentException(sprintf('Async message "%s" is quarantined.', $messageId->value));
        }

        $now = $this->clock->now();
        $availableAt =
            $options->availableAt ?? ($options->delay instanceof Duration ? $now->add($options->delay) : $now);

        $key = $options->key;
        if (null !== $key) {
            $existingId = $this->state->values['idsByKey'][$key] ?? null;
            if (null !== $existingId) {
                if ($options->replace) {
                    unset($this->state->values['messages'][$existingId->value]);
                }
                if ($existingId->value !== $messageId->value) {
                    unset($this->state->values['keysById'][$existingId->value][$key]);
                    if ([] === $this->state->values['keysById'][$existingId->value]) {
                        unset($this->state->values['keysById'][$existingId->value]);
                    }
                }
            }
            $this->state->values['idsByKey'][$key] = $messageId;
            $this->state->values['keysById'][$messageId->value][$key] = true;
        }

        $this->storeMessage($messageId, $envelope, $availableAt);

        return $messageId;
    }

    public function reserve(Duration $leaseDuration = new Duration(seconds: 30)): ?AsyncDelivery
    {
        $now = $this->clock->now();

        foreach ($this->state->values['messages'] as $id => $message) {
            if ($message['availableAt'] > $now) {
                continue;
            }

            if (null !== $message['leaseId'] && null !== $message['leasedUntil'] && $message['leasedUntil'] >= $now) {
                continue;
            }

            $messageId = new AsyncMessageId((string) $id);
            if ($message['attempts'] >= $this->retryPolicy->maxAttempts) {
                $this->quarantine(
                    new DeadLetter(
                        $messageId,
                        $message['envelope'],
                        $message['attempts'],
                        $now,
                        null,
                        'Delivery lease expired after its final attempt.',
                    ),
                );

                continue;
            }

            $leaseId = bin2hex(random_bytes(16));
            $leasedUntil = $now->add($leaseDuration);
            ++$message['attempts'];

            $this->state->values['messages'][$id] = [
                ...$message,
                'leaseId' => $leaseId,
                'leasedUntil' => $leasedUntil,
            ];

            return new AsyncDelivery($messageId, $message['envelope'], $leaseId, $message['attempts'], $leasedUntil);
        }

        return null;
    }

    public function acknowledge(AsyncDelivery $delivery): void
    {
        $message = $this->state->values['messages'][$delivery->messageId->value] ?? null;
        if (null === $message || $message['leaseId'] !== $delivery->leaseId) {
            return;
        }

        unset($this->state->values['messages'][$delivery->messageId->value]);
        $this->removeKeysFor($delivery->messageId);
    }

    public function release(AsyncDelivery $delivery, ?Duration $delay = null, ?\Throwable $reason = null): void
    {
        $message = $this->state->values['messages'][$delivery->messageId->value] ?? null;
        if (null === $message || $message['leaseId'] !== $delivery->leaseId) {
            return;
        }

        $now = $this->clock->now();
        if ($message['attempts'] >= $this->retryPolicy->maxAttempts) {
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
            $delay ??= $this->retryPolicy->retryDelay;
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
        if (null === $message || $message['leaseId'] !== $delivery->leaseId) {
            return;
        }

        $this->state->values['messages'][$delivery->messageId->value] = [
            ...$message,
            'leasedUntil' => $this->clock->now()->add($leaseDuration),
        ];
    }

    public function isEmpty(): bool
    {
        return [] === $this->state->values['messages'];
    }

    public function count(): int
    {
        return count($this->state->values['messages']);
    }

    public function countFailed(): int
    {
        return count($this->state->values['deadLetters']);
    }

    /** @return list<DeadLetter<AsyncEnvelope>> */
    public function listFailed(int $limit = 100, int $offset = 0): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new \InvalidArgumentException(
                'Dead letter pagination requires a positive limit and a non-negative offset.',
            );
        }

        $letters = array_values($this->state->values['deadLetters']);
        usort($letters, static function (DeadLetter $a, DeadLetter $b): int {
            $byFailureTime = $a->failedAt <=> $b->failedAt;

            return 0 === $byFailureTime ? strcmp($a->messageId->value, $b->messageId->value) : $byFailureTime;
        });

        return array_slice($letters, $offset, $limit);
    }

    /** @return DeadLetter<AsyncEnvelope>|null */
    public function inspectFailed(AsyncMessageId $messageId): ?DeadLetter
    {
        return $this->state->values['deadLetters'][$messageId->value] ?? null;
    }

    public function replayFailed(AsyncMessageId $messageId): bool
    {
        $deadLetter = $this->inspectFailed($messageId);
        if (null === $deadLetter) {
            return false;
        }

        $this->storeMessage($messageId, $deadLetter->envelope, $this->clock->now());
        unset($this->state->values['deadLetters'][$messageId->value]);

        return true;
    }

    private function storeMessage(AsyncMessageId $messageId, AsyncEnvelope $envelope, DatePoint $availableAt): void
    {
        $this->state->values['messages'][$messageId->value] = [
            'envelope' => $envelope,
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
        $this->state->values['deadLetters'][$messageId->value] = $deadLetter;
        unset($this->state->values['messages'][$messageId->value]);
        $this->removeKeysFor($messageId);
    }

    private function removeKeysFor(AsyncMessageId $messageId): void
    {
        foreach ($this->state->values['keysById'][$messageId->value] ?? [] as $key => $_) {
            unset($this->state->values['idsByKey'][$key]);
        }
        unset($this->state->values['keysById'][$messageId->value]);
    }
}
