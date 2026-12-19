<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\Sql\Where;

use function Ultra\Sql\sql;

require __DIR__ . '/vendor/autoload.php';

foreach (['ultra/dbal', 'doctrine/dbal', 'ultra/postgres'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException("Composing SQL unexpectedly installed {$package}.");
    }
}

$query = sql('SELECT id FROM documents {where}', where: new Where()->and('owner = ?', 7));
if ('SELECT id FROM documents WHERE (owner = ?)' !== $query->sql || [7] !== $query->params) {
    throw new LogicException('Expected a bound owner filter.');
}

echo "Consumer smoke passed.\n";
