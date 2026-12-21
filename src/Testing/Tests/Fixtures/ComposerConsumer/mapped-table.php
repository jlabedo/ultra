<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;

require __DIR__ . '/vendor/autoload.php';

if (!InstalledVersions::isInstalled('ultra/schema') || InstalledVersions::isInstalled('ultra/projection')) {
    throw new LogicException('Standalone MappedTable requires Schema and can run without Projection.');
}

$database = new InMemoryRowDatabase();
$adapter = new InMemoryMappedTableAdapter($database);
$definition = new TableDefinition(
    'documents',
    columns: [
        new ColumnDefinition('id', type: 'integer'),
        new ColumnDefinition('title', type: 'text'),
    ],
    primaryKey: ['id'],
    attributes: [new BatchedRowMapping()],
);
$rows = $adapter->compileRowSet($definition)();
$writer = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
$rows->withKey(1)->insert()->setColumn('title', 'Workshop');
$database->transactional($writer->flush(...));

if ($rows->hasPendingChanges() || ['title' => 'Workshop'] !== $rows->withKey(1)->get(['title'])) {
    throw new LogicException('Expected the compiled schema table to persist the document.');
}

echo "Consumer smoke passed.\n";
