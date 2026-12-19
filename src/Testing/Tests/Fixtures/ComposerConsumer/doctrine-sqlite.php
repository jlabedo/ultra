<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Doctrine\DBAL\DriverManager;
use Ultra\Dbal_Doctrine\Connection;

require __DIR__ . '/vendor/autoload.php';

foreach (['ultra/postgres', 'ultra/postgres-dbal', 'ultra/dbal-postgres', 'ultra/unit-of-work'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException("The standalone Doctrine adapter unexpectedly installed {$package}.");
    }
}

$db = new Connection(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
$db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
$db->pipeline(static fn() => $db->atomic(static fn() => $db->execute('INSERT INTO entries VALUES (?)', [42])));
if (42 !== $db->query('SELECT id FROM entries')->await()->fetchOne()) {
    throw new LogicException('Expected a committed SQLite row.');
}

echo "Consumer smoke passed.\n";
