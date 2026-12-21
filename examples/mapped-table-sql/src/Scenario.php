<?php

declare(strict_types=1);

namespace MappedTableSqlExample;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\Schema\ColumnDefinition;

/** A normal PHP callback and its isolated initial data. */
final readonly class Scenario
{
    /**
     * @param (\Closure(OptimisticRowSet, Connection, string): void)|(\Closure(BatchedRowSet, Connection, string): void) $work
     * @param list<array<string, mixed>> $initialRows
     * @param \Closure(Connection, string): void|null $prepare runs before seeding, e.g. to add a column
     * @param list<ColumnDefinition> $extraColumns additional columns declared by the scenario
     */
    public function __construct(
        public \Closure $work,
        public array $initialRows = [],
        public ?\Closure $prepare = null,
        public array $extraColumns = [],
        public OptimisticRowMapping|BatchedRowMapping $mapping = new OptimisticRowMapping(),
    ) {}
}
