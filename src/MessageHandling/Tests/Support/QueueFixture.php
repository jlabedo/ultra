<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests\Support;

use Doctrine\DBAL\Connection;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncRetryPolicy;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling_PostgresQueue\AsyncEnvelopeCodecInterface;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Messages\MessageTypeMap;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Time\StatickClock;

final readonly class QueueFixture
{
    public InMemoryQueue|PostgresAsyncQueue $queue;
    public string $tablePrefix;
    private InMemoryStorage $storage;

    public function __construct(
        public StatickClock $clock,
        public ?Connection $connection = null,
        private AsyncRetryPolicy $retryPolicy = new AsyncRetryPolicy(),
    ) {
        $this->tablePrefix = 'message_guarantees_' . bin2hex(random_bytes(4)) . '_';
        if (null === $connection) {
            $this->storage = new InMemoryStorage();
            $this->queue = $this->namedQueue('default');
            return;
        }
        foreach (new PostgresAsyncQueueSchema($this->tablePrefix)->createStatements() as $statement) {
            $connection->executeStatement($statement);
        }
        $this->queue = $this->peer($connection);
    }

    public function namedQueue(string $name, ?AsyncRetryPolicy $policy = null): InMemoryQueue|PostgresAsyncQueue
    {
        if (null === $this->connection) {
            return new InMemoryQueue($this->clock, $policy ?? $this->retryPolicy, $this->storage, $name);
        }
        return $this->peer($this->connection, $name, policy: $policy);
    }

    public function peer(
        Connection $connection,
        string $queueName = 'default',
        ?AsyncEnvelopeCodecInterface $codec = null,
        ?AsyncRetryPolicy $policy = null,
    ): PostgresAsyncQueue {
        return new PostgresAsyncQueue(
            PostgresTestSupport::sql($connection),
            $codec ?? new MapperAsyncEnvelopeCodec(
                new UltraNormalizer(),
                new MessageTypeMap(['test.message' => QueueMessage::class]),
            ),
            queueName: $queueName,
            tablePrefix: $this->tablePrefix,
            clock: $this->clock,
            workerId: 'test-worker',
            retryPolicy: $policy ?? $this->retryPolicy,
        );
    }

    public function count(): int
    {
        return null === $this->connection
            ? $this->queue->count()
            : (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->tablePrefix . 'messages');
    }

    public function close(): void
    {
        if (null === $this->connection)
            return;
        PostgresConnectionSupport::resetSharedConnection($this->connection);
        foreach (new PostgresAsyncQueueSchema($this->tablePrefix)->dropStatements() as $statement) {
            $this->connection->executeStatement($statement);
        }
    }
}
