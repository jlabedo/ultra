<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\Dbal_Postgres\Connection;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Postgres\Connection as Client;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;

require __DIR__ . '/vendor/autoload.php';

if (InstalledVersions::isInstalled('doctrine/dbal') || InstalledVersions::isInstalled('ultra/postgres-dbal')) {
    throw new LogicException('The standalone native adapter must work without Doctrine.');
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
}

$connection = new Connection(new Client($dsn));
$connection->execute('CREATE TEMP TABLE documents (id integer PRIMARY KEY, title text)');
$adapter = new PostgresMappedTableAdapter($connection);
$rows = $adapter->compileRowSet(
    new TableDefinition(
        'documents',
        columns: [new ColumnDefinition('id', type: 'integer'), new ColumnDefinition('title', type: 'text')],
        primaryKey: ['id'],
    ),
)();
$writer = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
$rows->withKey(1)->insert()->setColumn('title', 'Workshop');
$connection->transactions()->transactional($writer->flush(...));
$rows->withKey(1)->expectColumnValue('title', 'Workshop')->setColumn('title', 'Published');
$connection->transactions()->transactional($writer->flush(...));
if (['title' => 'Published'] !== $rows->withKey(1)->get(['title'])) {
    throw new LogicException('The native session did not persist the conditional update.');
}

echo "Consumer smoke passed.\n";
