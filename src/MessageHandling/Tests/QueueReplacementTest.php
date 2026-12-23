<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncMessageId;
use Ultra\MessageHandling\Async\AsyncRetryPolicy;
use Ultra\MessageHandling\Async\ScheduledQueueUnitOfWork;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\Tests\Support\QueueMessage;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\Messages\MessageTypeMap;
use Ultra\Testing\Concurrent\Cluster;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class QueueReplacementTest extends QueueTestCase
{
    #[DataProvider('backends')]
    public function test_replacement_keeps_only_the_latest_message_for_the_same_key(string $backend): void
    {
        $f = $this->fixture($backend);
        $f->queue->enqueue($this->envelope('old'), new AsyncEnqueueOptions(key: 'refresh', replace: true));
        $id = $f->queue->enqueue($this->envelope('new'), new AsyncEnqueueOptions(key: 'refresh', replace: true));
        static::assertSame(1, $f->count());
        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        static::assertSame($id->value, $delivery->messageId->value);
        static::assertSame('new', $delivery->envelope->message->value);
        $f->queue->acknowledge($delivery);
        static::assertNull($f->queue->reserve());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function replacementIds(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield $name . ' generated ID' => [$backend, false];
            yield $name . ' reused ID' => [$backend, true];
        }
    }

    #[DataProvider('replacementIds')]
    public function test_replacement_removes_all_pending_messages_for_the_same_key(string $backend, bool $reuseId): void
    {
        $f = $this->fixture($backend);
        $key = new AsyncEnqueueOptions(key: 'refresh');
        $previousId = $f->queue->enqueue($this->envelope('leased'), $key);
        static::assertSame($previousId->value, $f->queue->reserve()?->messageId->value);
        $f->queue->enqueue($this->envelope('unleased'), $key);
        static::assertSame(2, $f->count());

        $id = $f->queue->enqueue(
            $this->envelope('replacement'),
            new AsyncEnqueueOptions(messageId: $reuseId ? $previousId : null, key: 'refresh', replace: true),
        );

        static::assertSame(1, $f->count());
        $replacement = $f->queue->reserve();
        static::assertNotNull($replacement);
        static::assertSame(($reuseId ? $previousId : $id)->value, $replacement->messageId->value);
        static::assertSame('replacement', $replacement->envelope->message->value);
        static::assertSame(1, $replacement->attempts);
    }

    #[DataProvider('backends')]
    public function test_cancel_removes_all_matching_alarms_and_retries_only_in_the_target_queue(string $backend): void
    {
        $f = $this->fixture($backend);
        $key = 'order:42';
        $delay = Duration::seconds(30);
        $alarm = new AsyncEnqueueOptions(delay: $delay, key: $key);
        $f->queue->enqueue($this->envelope('retry'), new AsyncEnqueueOptions(key: $key));
        $retry = $f->queue->reserve();
        static::assertNotNull($retry);
        $f->queue->release($retry, $delay);
        $f->queue->enqueue($this->envelope('scheduled'), $alarm);
        $other = $f->namedQueue('other')->enqueue($this->envelope('other queue'), $alarm);
        $different = $f->queue->enqueue($this->envelope('other key'), new AsyncEnqueueOptions(key: 'order:43'));
        $f->queue->cancel($key);
        $f->queue->cancel($key);
        $unrelated = $f->queue->reserve();
        static::assertNotNull($unrelated);
        static::assertSame($different->value, $unrelated->messageId->value);
        $f->queue->acknowledge($unrelated);
        $f->clock->sleep($delay);
        static::assertSame($other->value, $f->queue->reserve()?->messageId->value);
        static::assertNull($f->queue->reserve(queues: ['default']));
    }

    #[DataProvider('backends')]
    public function test_cancel_invalidates_a_lease_without_affecting_a_later_alarm_with_the_same_id(string $backend): void
    {
        $f = $this->fixture($backend);
        $id = $f->queue->enqueue($this->envelope('first'), new AsyncEnqueueOptions(key: 'alarm'));
        $old = $f->queue->reserve();
        static::assertNotNull($old);
        $f->queue->cancel('alarm');
        static::assertSame(0, $f->count());
        $f->queue->enqueue($this->envelope('later'), new AsyncEnqueueOptions(messageId: $id, key: 'alarm'));
        $new = $f->queue->reserve();
        static::assertNotNull($new);
        $f->queue->release($old);
        $f->queue->acknowledge($old);
        static::assertSame(1, $f->count());
        static::assertNull($f->queue->reserve());
        $f->queue->acknowledge($new);
        static::assertSame(0, $f->count());
    }

    #[DataProvider('backends')]
    public function test_cancel_rejects_an_empty_key(string $backend): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->fixture($backend)->queue->cancel('');
    }

    /** @return iterable<string, array{bool}> */
    public static function keyedWrites(): iterable
    {
        yield 'enqueue' => [false];
        yield 'replace' => [true];
    }

    #[DataProvider('keyedWrites')]
    public function test_postgres_cancel_locks_an_absent_key_until_commit_and_allows_later_rescheduling(bool $replace): void
    {
        $f = $this->fixture('postgres');
        $other = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        try {
            $peer = $f->peer($other);
            $alarm = new AsyncEnqueueOptions(key: 'alarm', replace: $replace);
            $f->connection->beginTransaction();
            $f->queue->cancel('alarm');
            $other->beginTransaction();
            $other->executeStatement("SET LOCAL lock_timeout = '100ms'");
            try {
                $f->peer($other, 'other')->enqueue($this->envelope('independent'), $alarm);
                try {
                    $peer->enqueue($this->envelope('competing'), $alarm);
                    static::fail('A keyed enqueue must wait for cancellation even when the key is absent.');
                } catch (DriverException $e) {
                    static::assertSame('55P03', $e->getSQLState());
                }
            } finally {
                $other->rollBack();
            }
            $f->connection->commit();
            $id = $peer->enqueue($this->envelope('later'), $alarm);
            static::assertSame($id->value, $f->queue->reserve()?->messageId->value);
        } finally {
            $other->close();
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function competingAlarmWrites(): iterable
    {
        yield 'cancel' => [false, false];
        yield 'replace' => [true, false];
        yield 'batched cancel' => [false, true];
        yield 'batched replace' => [true, true];
    }

    #[Group('slow')]
    #[DataProvider('competingAlarmWrites')]
    public function test_concurrent_write_waits_for_acknowledgement_and_applies_to_the_rescheduled_named_alarm(
        bool $replace,
        bool $batch,
    ): void {
        $f = $this->fixture('postgres');
        $sender = $f->namedQueue('emails');
        $alarm = new AsyncEnqueueOptions(key: 'alarm', replace: true);
        $sender->enqueue($this->envelope('first'), $alarm);
        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        $holder = $f->connection;
        $dsn = (string) getenv('ULTRA_TEST_POSTGRES_DSN');
        $prefix = $f->tablePrefix;
        $now = (string) $f->clock->instant();
        $worker = null;
        $holder->beginTransaction();
        try {
            $holder->executeStatement("SET LOCAL lock_timeout = '4s'");
            $f->queue->acknowledge($delivery);
            $cluster = new Cluster(timeout: 8.0);
            $worker = $cluster->spawn(static function () use ($dsn, $prefix, $replace, $now, $batch): void {
                $connection = PostgresConnectionSupport::connection($dsn);
                try {
                    $queue = new PostgresAsyncQueue(
                        $connection,
                        new MapperAsyncEnvelopeCodec(
                            new UltraNormalizer(),
                            new MessageTypeMap(['test.message' => QueueMessage::class]),
                        ),
                        queueName: 'emails',
                        tablePrefix: $prefix,
                        clock: new StatickClock(new \DateTimeImmutable($now)),
                    );
                    $connection->executeStatement("SET lock_timeout = '5s'");
                    checkpoint('ready', (int) $connection->fetchOne('SELECT pg_backend_pid()'));
                    $sender = $batch ? new ScheduledQueueUnitOfWork($queue) : $queue;
                    if ($batch) {
                        $sender->cancel('another-key');
                    }
                    if ($replace) {
                        $sender->enqueue(
                            new AsyncEnvelope(new QueueMessage('concurrent'), MessageContext::empty()),
                            new AsyncEnqueueOptions(key: 'alarm', replace: true),
                        );
                    } else {
                        $sender->cancel('alarm');
                    }
                    if ($batch) {
                        $sender->flush();
                    }
                } finally {
                    $connection->close();
                }
            });
            $pid = $worker->awaitCheckpoint('ready')->payload;
            $worker->release('ready');
            $deadline = microtime(true) + 3;
            do {
                $blocked = (int) $holder->fetchOne('SELECT (pg_backend_pid() = ANY(pg_blocking_pids(?)))::int', [$pid]);
                if (1 === $blocked || null !== $worker->outcome()) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            static::assertSame(1, $blocked, 'The competing write must wait for the worker transaction.');
            $sender->enqueue($this->envelope('next'), $alarm);
            static::assertSame(1, $f->count());
            $holder->commit();
            $outcome = $worker->join();
            static::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            static::assertSame($replace ? 1 : 0, $f->count());
            if ($replace) {
                static::assertSame('concurrent', $f->queue->reserve()?->envelope->message->value);
            }
        } finally {
            PostgresConnectionSupport::resetSharedConnection($holder);
            $worker?->stop();
        }
    }

    public function test_in_memory_acknowledgement_clears_all_keys_for_a_message_id(): void
    {
        $f = $this->fixture();
        $id = new AsyncMessageId('1');
        $keys = ['10', '20'];
        foreach ($keys as $key) {
            $f->queue->enqueue($this->envelope('original'), new AsyncEnqueueOptions(messageId: $id, key: $key));
        }
        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        $f->queue->acknowledge($delivery);

        $f->queue->enqueue($this->envelope('reused ID'), new AsyncEnqueueOptions(messageId: $id));
        foreach ($keys as $key) {
            $f->queue->enqueue($this->envelope('replacement'), new AsyncEnqueueOptions(key: $key, replace: true));
        }

        static::assertSame(3, $f->count());
        static::assertSame('reused ID', $f->queue->reserve()?->envelope->message->value);
    }

    public function test_in_memory_acknowledgement_preserves_a_key_reassigned_to_another_message(): void
    {
        $f = $this->fixture();
        $options = new AsyncEnqueueOptions(key: 'refresh');
        $firstId = $f->queue->enqueue($this->envelope('first'), $options);
        $f->queue->enqueue($this->envelope('second'), $options);

        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        static::assertSame($firstId->value, $delivery->messageId->value);
        $f->queue->acknowledge($delivery);

        $replacement = new AsyncEnqueueOptions(key: 'refresh', replace: true);
        $replacementId = $f->queue->enqueue($this->envelope('replacement'), $replacement);
        static::assertSame(1, $f->count());
        static::assertSame($replacementId->value, $f->queue->reserve()?->messageId->value);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function replacementConflictTransactions(): iterable
    {
        yield 'memory' => ['memory', false];
        yield 'Postgres' => ['postgres', false];
        yield 'Postgres in a transaction' => ['postgres', true];
    }

    #[DataProvider('replacementConflictTransactions')]
    public function test_replacement_using_a_quarantined_message_id_preserves_the_pending_message(
        string $backend,
        bool $inTransaction,
    ): void {
        $f = $this->fixture($backend, new AsyncRetryPolicy(maxAttempts: 1));
        $failedId = $f->queue->enqueue($this->envelope('failed'));
        $failed = $f->queue->reserve();
        static::assertNotNull($failed);
        $f->queue->release($failed, reason: new \RuntimeException('failed'));
        if ($inTransaction) {
            $f->connection->beginTransaction();
        }
        $pendingId = $f->queue->enqueue(
            $this->envelope('pending'),
            new AsyncEnqueueOptions(key: 'refresh', replace: true),
        );

        try {
            $f->queue->enqueue(
                $this->envelope('invalid replacement'),
                new AsyncEnqueueOptions(messageId: $failedId, key: 'refresh', replace: true),
            );
            static::fail('Expected an enqueue to reject the quarantined message ID.');
        } catch (\InvalidArgumentException|UniqueConstraintViolationException) {
            static::assertNotNull($f->queue->inspectFailed($failedId));
            static::assertSame($pendingId->value, $f->queue->reserve()?->messageId->value);
        }
        if ($inTransaction) {
            $f->connection->commit();
        }
    }
}
