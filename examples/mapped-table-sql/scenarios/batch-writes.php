<?php

declare(strict_types=1);

use MappedTableSqlExample\Scenario;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;

return new Scenario(static function (BatchedRowSet $rows): void {
    $rows->withKey('a')->insert(['status' => 'draft']);
    $rows->withKey('a')->update(['status' => 'active']);
    $rows->withKey('b')->insert(['status' => 'active']);
    $rows->withKey('c')->insert(['note' => 'note only']);
}, mapping: new BatchedRowMapping());
