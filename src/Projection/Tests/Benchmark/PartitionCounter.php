<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Benchmark;

use Doctrine\DBAL\Connection;
use Ultra\Events\Attribute\Event as EventAttribute;
use Ultra\EventStore\Event;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;

function movement(string $id): Event
{
    return new Event(PartitionMovement::TYPE, ['partitionId' => $id], ['partitionId' => $id]);
}

#[EventAttribute(PartitionMovement::TYPE)]
final readonly class PartitionMovement
{
    public const string TYPE = 'benchmark.partition.movement';

    public function __construct(
        public string $partitionId,
    ) {}
}

#[Projection(name: 'benchmark_partition_count', partitionBy: 'partitionId', synchronous: true)]
final class PartitionCounter
{
    public int $applied = 0;

    /** @var array<array-key, int> */
    private array $pending = [];

    public function __construct(
        private readonly Connection $connection,
    ) {}

    #[ProjectionHandler]
    public function onMovement(PartitionMovement $event): void
    {
        $id = $event->partitionId;
        $this->pending[$id] = ($this->pending[$id] ?? 0) + 1;
        ++$this->applied;
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        foreach ($this->pending as $id => $count) {
            $this->connection->executeStatement(
                'INSERT INTO partition_counts (id, event_count) VALUES (?, ?)
                 ON CONFLICT (id) DO UPDATE SET event_count = partition_counts.event_count + EXCLUDED.event_count',
                [(string) $id, $count],
            );
        }
        $this->pending = [];
    }
}
