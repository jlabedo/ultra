<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

#[Projection(name: 'buffered_projection', partitionBy: 'courseId')]
final class BufferedProjection implements UnitOfWorkParticipant
{
    private readonly BatchedRowSet $courses;
    private readonly BatchedRowSet $index;
    private readonly MappedTableUnitOfWork $persistence;

    public ?string $failAt = null;

    public function __construct(
        Connection $connection,
        public readonly string $coursesTable,
        public readonly string $indexTable,
    ) {
        $adapter = new PostgresMappedTableAdapter($connection);
        $columns = [
            new ColumnDefinition('id', type: 'text'),
            new ColumnDefinition('name', type: 'text'),
        ];
        $this->courses = $adapter->compileRowSet(
            new TableDefinition(
                $coursesTable,
                columns: $columns,
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $this->index = $adapter->compileRowSet(
            new TableDefinition(
                $indexTable,
                columns: $columns,
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $this->persistence = new MappedTableUnitOfWork([
            $coursesTable => $this->courses,
            $indexTable => $this->index,
        ], $adapter);
    }

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event): void
    {
        $this->courses->withKey($event->courseId)->insert()->setColumn('name', $event->name);
        $this->index
            ->withKey($event->courseId)
            ->insert()
            ->setColumn('name', 'buffer' === $this->failAt ? 'rejected' : $event->name);
        $this->failIf('apply');
    }

    public function hasPendingChanges(): bool
    {
        return $this->persistence->hasPendingChanges();
    }

    public function flush(): void
    {
        $this->persistence->flush();
    }

    public function clear(): void
    {
        $this->persistence->clear();
    }

    private function failIf(string $stage): void
    {
        if ($stage === $this->failAt) {
            throw new \RuntimeException('Failed ' . $stage . '.');
        }
    }
}
