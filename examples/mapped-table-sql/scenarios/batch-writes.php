<?php

declare(strict_types=1);

use MappedTableSqlExample\Scenario;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;

return new Scenario(static function (BatchedRowSet $rows): void {
    $rows->withKey('a')->insert()->setColumn('status', 'draft');
    $rows->withKey('a')->setColumn('status', 'active');
    $rows->withKey('b')->insert()->setColumn('status', 'active');
    $rows->withKey('c')->insert()->setColumn('note', 'note only');
}, mapping: new BatchedRowMapping());
