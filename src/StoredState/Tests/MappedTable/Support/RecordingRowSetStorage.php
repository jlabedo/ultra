<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Support;

use Ultra\MappedTable\GuardLockMode;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Storage\RowSetStorage;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;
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

    public function row(MappedKey $key, array $columns = []): Future
    {
        ++$this->reads;
        $this->rowProjections[] = $columns;
        return Futures::value(false);
    }

    public function rows(array $columns = [], ?MappedKey $owner = null): Future
    {
        ++$this->reads;
        return Futures::value([]);
    }

    public function rowsByKeys(array $keys, array $columns): Future
    {
        ++$this->reads;

        return Futures::value([]);
    }

    /** @return array{MappedRowSet, MappedTableUnitOfWork} */
    public function assemble(): array
    {
        $adapter = new class($this) extends MappedTableAdapter {
            public function __construct(
                private readonly RecordingRowSetStorage $storage,
            ) {}

            public function createDefined(MappedRowSetMetadata $mapping): MappedRowSet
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
