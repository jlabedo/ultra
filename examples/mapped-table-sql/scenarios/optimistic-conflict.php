<?php

declare(strict_types=1);

use MappedTableSqlExample\Scenario;
use Ultra\MappedTable\OptimisticRowSet;

return new Scenario(
    static function (OptimisticRowSet $rows): void {
        $rows->withKey('a')->expectColumnValue('status', 'pending')->setColumn('status', 'active');
        // The first batch contains a stale expectation, so its successful write must roll back.
        $rows->withKey('b')->expectColumnValue('status', 'pending')->setColumn('status', 'active');
        $rows->withKey('c')->expectColumnValue('status', 'pending')->setColumn('note', 'next batch');
    },
    initialRows: [
        ['id' => 'a', 'status' => 'pending'],
        ['id' => 'b', 'status' => 'changed'],
        ['id' => 'c', 'status' => 'pending'],
    ],
);
