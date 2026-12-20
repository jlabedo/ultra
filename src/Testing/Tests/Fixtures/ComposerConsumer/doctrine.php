<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Doctrine\DBAL\DriverManager;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres_Doctrine\Connection;
use Ultra\Postgres_Doctrine\Driver;

require __DIR__ . '/vendor/autoload.php';

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the Doctrine connection.');
}

if (InstalledVersions::isInstalled('ultra/unit-of-work') && !InstalledVersions::isInstalled('ultra/ultra')) {
    throw new LogicException('The standalone Doctrine adapter installed UnitOfWork.');
}
$doctrine = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($dsn)]);
$db = new Connection($doctrine);
$native = new Connection($doctrine, pipelineSize: 64);
$db->execute('CREATE TEMP TABLE documents (id integer PRIMARY KEY)')->await();
$doctrine->beginTransaction();
try {
    $db->execute('INSERT INTO documents VALUES (?)', [1])->await();
    $native->execute('INSERT INTO documents VALUES (?)', [2])->await();
    if (2 !== $doctrine->fetchOne('SELECT count(*) FROM documents')) {
        throw new LogicException('Doctrine must see both writes on its own session.');
    }
} finally {
    $doctrine->rollBack();
}
if (0 !== $db->query('SELECT count(*) FROM documents')->await()->fetchOne()) {
    throw new LogicException('Doctrine must roll back both writes.');
}

echo "Consumer smoke passed.\n";
