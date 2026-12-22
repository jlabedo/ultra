<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Support;

use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\GuardLockMode;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Storage\RowSetStorage;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

final class RecordingRowSetStorage implements RowSetStorage
{
    public int $reads = 0;

    /** @var list<list<string>> */
    public array $rowProjections = [];

    /** @var list<RowSetUpdatePlan> */
    public array $batches = [];

    public function keyColumns(): array
    {
        return ['id'];
    }

    public function row(MappedKey $key, array $columns = []): array|false
    {
        ++$this->reads;
        $this->rowProjections[] = $columns;
        return false;
    }

    public function rows(array $columns = [], ?MappedKey $owner = null): array
    {
        ++$this->reads;
        return [];
    }

    public function rowsByKeys(array $keys, array $columns): array
    {
        ++$this->reads;
        $this->rowProjections[] = $columns;

        return [];
    }

    /** @return array{OptimisticRowSet|BatchedRowSet, MappedTableUnitOfWork} */
    public function assemble(bool $batched = false): array
    {
        $adapter = new class($this) extends MappedTableAdapter {
            public function __construct(
                private readonly RecordingRowSetStorage $storage,
            ) {}

            public function createDefined(MappedRowSetMetadata $mapping): BatchedRowSet|OptimisticRowSet
            {
                return $this->bind($mapping, $this->storage);
            }

            public function assertActiveTransaction(): void {}

            public function acquireGuardLock(string $namespace, string $key, GuardLockMode $mode): void {}
        };
        $schema = new SchemaDefinition([
            new TableDefinition(
                'rows',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [$batched ? new BatchedRowMapping() : new OptimisticRowMapping()],
            ),
        ]);
        $rows = $adapter->compileRowSet($schema->table('rows'))();

        return [$rows, new MappedTableUnitOfWork(['rows' => $rows], $adapter)];
    }

    public function check(RowSetUpdatePlan $plan): void
    {
        $this->batches[] = $plan;
    }

    public function writeRows(array $writes): void {}

    public function deleteExcludedRows(RowSetUpdatePlan $plan): void {}
}
