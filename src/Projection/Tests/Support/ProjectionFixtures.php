<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Ultra\EventStore\Event;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Time\Instant;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

abstract class CourseProjectionBase
{
    /** @var list<array{courseId: string, name: string}> */
    public array $stored = [];
    /** @var list<array<array-key, mixed>> */
    public array $receivedMetadata = [];
    /** @var list<Instant> */
    public array $occurrenceTimes = [];

    public function __construct(
        public ?Connection $connection = null,
        public string $table = '',
    ) {}

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event, Event $envelope): void
    {
        $this->receivedMetadata[] = $envelope->metadata;
        $this->occurrenceTimes[] = $envelope->occurredAt;
        $this->write(['courseId' => $event->courseId, 'name' => $event->name]);
    }

    /** @param array{courseId: string, name: string} $row */
    protected function write(array $row): void
    {
        $this->persist($row);
    }

    /** @param array{courseId: string, name: string} $row */
    protected function persist(array $row): void
    {
        if (null === $this->connection) {
            $this->stored[] = $row;
        } else {
            $this->connection->executeStatement(
                'INSERT INTO ' . $this->table . ' (course_id, name) VALUES (?, ?)',
                array_values($row),
            );
        }
    }

    /** @return list<string> */
    public function names(): array
    {
        return null === $this->connection
            ? array_column($this->stored, 'name')
            : $this->connection->fetchFirstColumn('SELECT name FROM ' . $this->table . ' ORDER BY position');
    }
}

#[Projection(name: 'course_projection', partitionBy: 'courseId')]
class BufferedCourseProjection extends CourseProjectionBase implements UnitOfWorkParticipant
{
    /** @var list<array{courseId: string, name: string}> */
    public array $pending = [];
    public int $clears = 0;

    protected function write(array $row): void
    {
        $this->pending[] = $row;
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->pending;
    }

    public function flush(): void
    {
        foreach ($this->pending as $row) {
            $this->persist($row);
        }
        $this->pending = [];
    }

    public function clear(): void
    {
        ++$this->clears;
        $this->pending = [];
    }
}

#[Projection(name: 'synchronous_buffered_course_projection', partitionBy: 'courseId', synchronous: true)]
#[AsTaggedItem(priority: 5)]
final class SynchronousBufferedCourseProjection extends BufferedCourseProjection {}

#[Projection(name: 'course_projection', partitionBy: 'courseId')]
final class CourseProjection extends CourseProjectionBase {}

final readonly class CourseProjectionFixture
{
    public CourseProjectionBase $projection;
    public ProjectionRuntime $runtime;
    public ProjectionCatalog $catalog;
    public \Ultra\Projection\InMemory\InMemoryProjectionRefresh|\Ultra\Projection_Postgres\PostgresProjectionRefresh $refresh;
    public ProjectingEventStore $store;

    public function __construct(
        public ProjectionFixture $fixture,
    ) {
        $table = $fixture->prefix . 'course_model';
        if (null !== $fixture->connection) {
            $fixture->registerReadModel($table);
            $fixture->connection->executeStatement(
                'CREATE TABLE ' . $table . ' (position BIGSERIAL PRIMARY KEY, course_id TEXT, name TEXT)',
            );
        }
        $this->projection = new CourseProjection($fixture->connection, $table);
        $this->runtime = new ProjectionRuntime($this->projection, new UltraNormalizer());
        $this->catalog = new ProjectionCatalog($this->runtime);
        $this->refresh = $fixture->refresh($this->catalog);
        $this->store = new ProjectingEventStore($fixture->store, $this->refresh);
    }

    public function worker(): \Ultra\Projection\InMemory\InMemoryProjectionRefresh|\Ultra\CacheRefresh_Postgres\RefreshWorker
    {
        return $this->refresh instanceof \Ultra\Projection\InMemory\InMemoryProjectionRefresh
            ? $this->refresh
            : $this->refresh->worker();
    }
}

final class BufferedProjectionRows implements UnitOfWorkParticipant
{
    public array $pending = [];
    public array $stored = [];
    public int $flushes = 0;

    public function hasPendingChanges(): bool
    {
        return [] !== $this->pending;
    }

    public function flush(): void
    {
        ++$this->flushes;
        array_push($this->stored, ...$this->pending);
        $this->pending = [];
    }

    public function clear(): void
    {
        $this->pending = [];
    }
}

#[Projection(name: 'buffered_rows_projection', partitionBy: 'courseId')]
final readonly class BufferedRowsProjection
{
    public function __construct(
        public BufferedProjectionRows $rows,
    ) {}

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event): void
    {
        $this->rows->pending[] = $event->name;
    }
}

#[Projection(name: 'second_buffered_rows_projection', partitionBy: 'courseId')]
final readonly class SecondBufferedRowsProjection
{
    public function __construct(
        private BufferedProjectionRows $rows,
    ) {}

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event): void
    {
        $this->rows->pending[] = 'second:' . $event->name;
    }
}

#[Projection(name: 'missing_partition')]
final class MissingPartitionProjection {}
