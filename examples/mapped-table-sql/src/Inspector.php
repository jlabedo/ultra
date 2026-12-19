<?php

declare(strict_types=1);

namespace MappedTableSqlExample;

use Doctrine\DBAL\Connection;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\SqlTrace;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

/** Runs one row-set scenario on a dedicated, already instrumented connection. */
final readonly class Inspector
{
    public function __construct(
        private Connection $connection,
        private SqlTrace $trace,
    ) {}

    public function run(Scenario $scenario): Inspection
    {
        $this->trace->clear();
        $tableName = 'ultra_sql_' . bin2hex(random_bytes(8));
        $quoted = $this->connection->quoteSingleIdentifier($tableName);
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($this->connection));
        $schema = new SchemaDefinition([
            new TableDefinition(
                $tableName,
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                    ...$scenario->extraColumns,
                ],
                primaryKey: ['id'],
                attributes: [$scenario->mapping],
            ),
        ]);
        $rows = $adapter->compileRowSet($schema->table($tableName))();
        $unitOfWork = new UnitOfWork(new MappedTableUnitOfWork([
            $tableName => $rows,
        ], $adapter), new DbalTransactionManager($this->connection));
        $plan = null;
        $error = null;
        $cleanupError = null;

        try {
            $this->trace->during('setup', function () use ($scenario, $tableName, $quoted): void {
                $this->connection->executeStatement(
                    'CREATE TEMPORARY TABLE ' . $quoted . ' (id TEXT PRIMARY KEY, status TEXT, note TEXT)',
                );
                $scenario->prepare?->__invoke($this->connection, $tableName);
                foreach ($scenario->initialRows as $row) {
                    $this->connection->insert($tableName, $row);
                }
            });

            $this->trace->during('scenario', function () use ($unitOfWork, $scenario, $rows, $tableName, &$plan): void {
                $unitOfWork->run(function () use ($scenario, $rows, $tableName, &$plan): void {
                    try {
                        ($scenario->work)($rows, $this->connection, $tableName);
                    } finally {
                        // The runner clears after both work and flush failures; retain the snapshot first.
                        $plan = $rows->updatePlan();
                    }
                });
            });
        } catch (\Throwable $exception) {
            $error = $exception;
        } finally {
            try {
                $this->trace->during('cleanup', function () use ($quoted): void {
                    while ($this->connection->isTransactionActive()) {
                        $this->connection->rollBack();
                    }
                    $this->connection->executeStatement('DROP TABLE IF EXISTS pg_temp.' . $quoted);
                });
            } catch (\Throwable $exception) {
                $cleanupError = $exception;
            }
        }

        return new Inspection($tableName, $plan, $this->trace->entries(), $error, $cleanupError);
    }
}
