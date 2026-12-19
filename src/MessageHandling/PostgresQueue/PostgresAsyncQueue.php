<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_PostgresQueue;

use Ultra\Dbal\Connection;
use Ultra\MessageHandling\Async\AsyncDelivery;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaders;
use Ultra\MessageHandling\Async\AsyncMessageBatchSender;
use Ultra\MessageHandling\Async\AsyncMessageId;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncRetryPolicy;
use Ultra\MessageHandling\Async\DeadLetter;
use Ultra\MessageHandling\Async\DeadLetterQueue;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\SystemClock;

/** @implements DeadLetterQueue<EncodedAsyncEnvelope> */
final readonly class PostgresAsyncQueue implements AsyncMessageBatchSender, AsyncMessageReceiver, DeadLetterQueue
{
    public const string DEFAULT_TABLE_PREFIX = 'async_queue_';

    private const int ENCODING_BATCH_SIZE = 64;

    private string $workerId;

    public function __construct(
        private Connection $connection,
        private AsyncEnvelopeCodecInterface $codec,
        private string $queueName = 'default',
        private string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
        private ClockInterface $clock = new SystemClock(),
        ?string $workerId = null,
        private AsyncRetryPolicy $retryPolicy = new AsyncRetryPolicy(),
    ) {
        $this->workerId = $workerId ?? (string) gethostname() . '-' . bin2hex(random_bytes(8));
    }

    public function enqueue(AsyncEnvelope $envelope, ?AsyncEnqueueOptions $options = null): AsyncMessageId
    {
        $options ??= new AsyncEnqueueOptions();
        [$id, $sql, $params] = $this->prepare($envelope, $options);
        if ($options->replace) {
            // A conflicting replacement must leave the caller's transaction usable.
            $this->connection->atomic(fn() => $this->connection->execute($sql, $params));
        } else {
            $this->connection->execute($sql, $params)->await();
        }

        return $id;
    }

    public function enqueueBatch(array $messages): void
    {
        $active = $this->connection->transactions()->isTransactionActive();
        $commands = [];
        foreach ($messages as ['envelope' => $envelope, 'options' => $options]) {
            if (!$active || $options->replace) {
                // A replacement may remove earlier messages and needs its own recovery scope.
                $this->submit($commands);
                $commands = [];
                $this->enqueue($envelope, $options);
                continue;
            }

            // Encode before submitting so a custom codec can still use the session.
            [, $sql, $params] = $this->prepare($envelope, $options);
            $commands[] = [$sql, $params];
            if (self::ENCODING_BATCH_SIZE === count($commands)) {
                $this->submit($commands);
                $commands = [];
            }
        }
        $this->submit($commands);
    }

    /** @param list<array{string, list<mixed>}> $commands */
    private function submit(array $commands): void
    {
        if ([] === $commands) {
            return;
        }
        foreach ($commands as [$sql, $params]) {
            $this->connection->execute($sql, $params);
        }
        $this->connection->synchronize();
    }

    /** @return array{AsyncMessageId, string, list<mixed>} */
    private function prepare(AsyncEnvelope $envelope, AsyncEnqueueOptions $options): array
    {
        $messageId = $options->messageId ?? AsyncMessageId::generate();
        $encoded = $this->codec->encode($envelope);
        $now = $this->clock->instant();
        $availableAt =
            $options->availableAt ?? ($options->delay instanceof Duration ? $now->add($options->delay) : $now);

        $table = $this->messagesTable();
        $insert = "INSERT INTO {$table} (
            id, queue_name, body, headers, attributes, schedule_key, available_at, created_at, updated_at, max_attempts, retry_delay_us
        )";
        $values = "?, ?, decode(?, 'hex'), CAST(? AS JSONB), CAST(? AS JSONB), ?,
            CAST(? AS TIMESTAMPTZ), CAST(? AS TIMESTAMPTZ), CAST(? AS TIMESTAMPTZ), ?, ?";
        $parameters = [
            $messageId->value,
            $this->queueName,
            bin2hex($encoded->body),
            $this->encodeJsonObject($encoded->headers->all(), 'async headers'),
            $this->encodeJsonObject($encoded->attributes, 'async attributes'),
            $options->key,
            (string) $availableAt,
            (string) $now,
            (string) $now,
            $this->retryPolicy->maxAttempts,
            $this->retryPolicy->retryDelay?->inMicroseconds() ?? 0,
        ];
        if (!$options->replace) {
            return [$messageId, "{$insert} VALUES ({$values})", $parameters];
        }

        // Consume the complete DELETE result before inserting so the replacement can reuse a deleted ID.
        $sql = "WITH removed AS (
            DELETE FROM {$table} WHERE queue_name = ? AND schedule_key = ? AND failed_at IS NULL
            RETURNING 1
        )
        {$insert}
        SELECT {$values}
        WHERE (SELECT count(*) FROM removed) >= 0";
        return [$messageId, $sql, [$this->queueName, $options->key, ...$parameters]];
    }

    /** @param list<string> $queues Empty selects all queues in this store. */
    public function reserve(Duration $leaseDuration = new Duration(seconds: 30), array $queues = []): ?AsyncDelivery
    {
        $leaseId = bin2hex(random_bytes(16));

        do {
            $row = $this->leaseNextMessage($leaseId, $leaseDuration, $queues);
        } while (false !== $row && null !== $row['failed_at']);

        if (false === $row) {
            return null;
        }

        $messageId = new AsyncMessageId((string) $row['id']);
        try {
            $encoded = $this->readEncodedEnvelope($row);
            $envelope = $this->codec->decode($encoded->body, $encoded->headers, $encoded->attributes);

            return new AsyncDelivery(
                $messageId,
                $envelope,
                $leaseId,
                (int) $row['attempts'],
                Instant::parse((string) $row['leased_until']),
                (string) $row['queue_name'],
            );
        } catch (\Throwable $exception) {
            $this->releaseLease($messageId, (string) $row['queue_name'], $leaseId, null, $exception);

            throw $exception;
        }
    }

    public function acknowledge(AsyncDelivery $delivery): void
    {
        $this->connection
            ->execute(
                sprintf(
                    'DELETE FROM %s WHERE id = ? AND queue_name = ? AND lease_id = ? AND failed_at IS NULL',
                    $this->messagesTable(),
                ),
                [$delivery->messageId->value, $delivery->queueName, $delivery->leaseId],
            )
            ->await();
    }

    public function release(AsyncDelivery $delivery, ?Duration $delay = null, ?\Throwable $reason = null): void
    {
        $this->releaseLease($delivery->messageId, $delivery->queueName, $delivery->leaseId, $delay, $reason);
    }

    public function renew(AsyncDelivery $delivery, Duration $leaseDuration = new Duration(seconds: 30)): void
    {
        $now = $this->clock->instant();

        $this->connection
            ->execute(
                sprintf(
                    'UPDATE %s
                 SET leased_until = CAST(? AS TIMESTAMPTZ),
                     updated_at = CAST(? AS TIMESTAMPTZ)
                 WHERE id = ? AND queue_name = ? AND lease_id = ? AND failed_at IS NULL',
                    $this->messagesTable(),
                ),
                [
                    (string) $now->add($leaseDuration),
                    (string) $now,
                    $delivery->messageId->value,
                    $delivery->queueName,
                    $delivery->leaseId,
                ],
            )
            ->await();
    }

    public function countFailed(): int
    {
        return (int) $this->connection
            ->query(
                sprintf(
                    'SELECT COUNT(*) FROM %s WHERE queue_name = ? AND failed_at IS NOT NULL',
                    $this->messagesTable(),
                ),
                [$this->queueName],
            )
            ->await()
            ->fetchOne();
    }

    /** @return list<DeadLetter<EncodedAsyncEnvelope>> */
    public function listFailed(int $limit = 100, int $offset = 0): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new \InvalidArgumentException('Dead-letter limit must be positive and offset must be non-negative.');
        }

        $rows = $this->connection->query(sprintf('SELECT id, encode(body, \'hex\') AS body, headers, attributes, attempts, failed_at, failure_class, failure_message
                 FROM %s
                 WHERE queue_name = ? AND failed_at IS NOT NULL
                 ORDER BY failed_at ASC, id ASC
                 LIMIT ? OFFSET ?', $this->messagesTable()), [
            $this->queueName,
            $limit,
            $offset,
        ])->await()->fetchAllAssociative();

        return array_map($this->readDeadLetter(...), $rows);
    }

    /** @return DeadLetter<EncodedAsyncEnvelope>|null */
    public function inspectFailed(AsyncMessageId $messageId): ?DeadLetter
    {
        $row = $this->connection
            ->query(
                sprintf(
                    'SELECT id, encode(body, \'hex\') AS body, headers, attributes, attempts, failed_at, failure_class, failure_message
                 FROM %s
                 WHERE queue_name = ? AND id = ? AND failed_at IS NOT NULL',
                    $this->messagesTable(),
                ),
                [$this->queueName, $messageId->value],
            )
            ->await()
            ->fetchAssociative();

        return false === $row ? null : $this->readDeadLetter($row);
    }

    public function replayFailed(AsyncMessageId $messageId): bool
    {
        $now = $this->clock->instant();

        return 1 === $this->connection
            ->execute(
                sprintf(
                    'UPDATE %s
                 SET enqueue_position = DEFAULT, failed_at = NULL,
                     failure_class = NULL,
                     failure_message = NULL,
                     schedule_key = NULL,
                     attempts = 0,
                     available_at = CAST(? AS TIMESTAMPTZ),
                     updated_at = CAST(? AS TIMESTAMPTZ)
                 WHERE queue_name = ? AND id = ? AND failed_at IS NOT NULL',
                    $this->messagesTable(),
                ),
                [(string) $now, (string) $now, $this->queueName, $messageId->value],
            )
            ->await();
    }

    /** @param list<string> $queues
     * @return array<string, mixed>|false */
    private function leaseNextMessage(string $leaseId, Duration $leaseDuration, array $queues): array|false
    {
        $filter = [] === $queues ? '' : 'AND queue_name = ANY(?::text[])';
        // The selected row is locked before either granting a new lease or quarantining an exhausted delivery.
        $now = $this->clock->instant();

        return $this->connection
            ->query(
                sprintf(
                    "WITH next_message AS (
                    SELECT id, attempts >= COALESCE(max_attempts, ?) AS exhausted
                    FROM %s
                    WHERE failed_at IS NULL {$filter}
                      AND available_at <= CAST(? AS TIMESTAMPTZ)
                      AND (lease_id IS NULL OR leased_until < CAST(? AS TIMESTAMPTZ))
                    ORDER BY enqueue_position ASC
                    FOR UPDATE SKIP LOCKED
                    LIMIT 1
                )
                UPDATE %s q
                SET lease_id = CASE WHEN next_message.exhausted THEN NULL ELSE ? END,
                    leased_until = CASE WHEN next_message.exhausted THEN NULL ELSE CAST(? AS TIMESTAMPTZ) END,
                    leased_by = CASE WHEN next_message.exhausted THEN NULL ELSE ? END,
                    attempts = CASE WHEN next_message.exhausted THEN q.attempts ELSE q.attempts + 1 END,
                    failed_at = CASE WHEN next_message.exhausted THEN CAST(? AS TIMESTAMPTZ) END,
                    failure_message = CASE WHEN next_message.exhausted THEN
                        CASE WHEN q.lease_id IS NULL THEN 'Delivery attempt limit was reached.'
                        ELSE 'Delivery lease expired after its final attempt.' END
                    END,
                    updated_at = CAST(? AS TIMESTAMPTZ)
                FROM next_message
                WHERE q.id = next_message.id
                RETURNING q.id, q.queue_name, q.attempts, q.leased_until, q.failed_at,
                    CASE WHEN NOT next_message.exhausted THEN encode(q.body, 'hex') END AS body,
                    CASE WHEN NOT next_message.exhausted THEN q.headers END AS headers,
                    CASE WHEN NOT next_message.exhausted THEN q.attributes END AS attributes",
                    $this->messagesTable(),
                    $this->messagesTable(),
                ),
                [
                    $this->retryPolicy->maxAttempts,
                    ...([] === $queues ? [] : [new ArrayCodec()->encode($queues)]),
                    (string) $now,
                    (string) $now,
                    $leaseId,
                    (string) $now->add($leaseDuration),
                    $this->workerId,
                    (string) $now,
                    (string) $now,
                ],
            )
            ->await()
            ->fetchAssociative();
    }

    private function releaseLease(
        AsyncMessageId $messageId,
        string $queueName,
        string $leaseId,
        ?Duration $delay,
        ?\Throwable $reason,
    ): void {
        $now = $this->clock->instant();
        $delayUs = $delay?->inMicroseconds() ?? (null === $reason ? 0 : null);
        $failureClass = null !== $reason ? $this->postgresText($reason::class) : null;
        $failureMessage = null !== $reason
            ? $this->postgresText($reason->getMessage())
            : 'Delivery was released after its final attempt.';

        $this->connection
            ->execute(
                sprintf(
                    'UPDATE %s
                 SET lease_id = NULL,
                     leased_until = NULL,
                     leased_by = NULL,
                     available_at = release.at + COALESCE(CAST(? AS bigint), retry_delay_us, CAST(? AS bigint)) * INTERVAL \'1 microsecond\',
                     updated_at = release.at,
                     failed_at = CASE WHEN attempts >= COALESCE(max_attempts, release.fallback_attempts) THEN release.at END,
                     failure_class = CASE WHEN attempts >= COALESCE(max_attempts, release.fallback_attempts) THEN ? END,
                     failure_message = CASE WHEN attempts >= COALESCE(max_attempts, release.fallback_attempts) THEN ? END
                 FROM (VALUES (CAST(? AS TIMESTAMPTZ), CAST(? AS integer))) AS release(at, fallback_attempts)
                 WHERE id = ? AND queue_name = ? AND lease_id = ? AND failed_at IS NULL',
                    $this->messagesTable(),
                ),
                [
                    $delayUs,
                    $this->retryPolicy->retryDelay?->inMicroseconds() ?? 0,
                    $failureClass,
                    $failureMessage,
                    (string) $now,
                    $this->retryPolicy->maxAttempts,
                    $messageId->value,
                    $queueName,
                    $leaseId,
                ],
            )
            ->await();
    }

    /**
     * @param array<string, mixed> $row
     * @return DeadLetter<EncodedAsyncEnvelope>
     */
    private function readDeadLetter(array $row): DeadLetter
    {
        return new DeadLetter(
            new AsyncMessageId((string) $row['id']),
            $this->readEncodedEnvelope($row),
            (int) $row['attempts'],
            Instant::parse((string) $row['failed_at']),
            null === $row['failure_class'] ? null : (string) $row['failure_class'],
            (string) $row['failure_message'],
        );
    }

    /** @param array<string, mixed> $row */
    private function readEncodedEnvelope(array $row): EncodedAsyncEnvelope
    {
        return new EncodedAsyncEnvelope(
            pack('H*', (string) $row['body']),
            AsyncHeaders::fromArray($this->decodeJsonObject($row['headers'], 'async headers')),
            $this->decodeJsonObject($row['attributes'], 'async attributes'),
        );
    }

    private function postgresText(string $text): string
    {
        $text = str_replace("\0", '\0', $text);
        if (1 === preg_match('//u', $text)) {
            return $text;
        }

        /** @var string */
        return json_decode(
            json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function messagesTable(): string
    {
        return $this->tablePrefix . 'messages';
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function encodeJsonObject(array $value, string $description): string
    {
        if (!$this->isJsonObject($value)) {
            throw new \InvalidArgumentException(sprintf('%s must be a JSON object.', ucfirst($description)));
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Unable to encode %s.', $description), previous: $e);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeJsonObject(mixed $json, string $description): array
    {
        if (!is_string($json)) {
            throw new \RuntimeException(sprintf('Postgres returned non-string %s JSON.', $description));
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Unable to decode %s.', $description), previous: $e);
        }

        if (!is_array($decoded) || !$this->isJsonObject($decoded)) {
            throw new \RuntimeException(sprintf('Decoded %s must be a JSON object.', $description));
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $value
     */
    private function isJsonObject(array $value): bool
    {
        return [] === $value || !array_is_list($value);
    }
}
