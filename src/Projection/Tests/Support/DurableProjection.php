<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Doctrine\DBAL\Connection;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectionEvent;

#[Projection(name: 'durable_projection', partitionBy: 'courseId')]
class DurableProjection
{
    public ?string $failAt = null;

    public function __construct(
        public readonly Connection $connection,
        public readonly string $table,
    ) {}

    /** @var list<int> */
    public array $sequences = [];

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event, ProjectionEvent $record): void
    {
        $this->sequences[] = $record->sequence;
        $this->record('apply', $event->courseId, $event->name);
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        $this->record('flush');
    }

    /** @return list<array{action: string, course_id: ?string, name: ?string}> */
    public function rows(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT action, course_id, name FROM ' . $this->table . ' ORDER BY position',
        );
    }

    private function record(string $action, ?string $id = null, ?string $name = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ' . $this->table . ' (action, course_id, name) VALUES (?, ?, ?)',
            [$action, $id, $name],
        );
        if ($action === $this->failAt) {
            throw new \RuntimeException('Failed ' . $action . '.');
        }
    }
}
