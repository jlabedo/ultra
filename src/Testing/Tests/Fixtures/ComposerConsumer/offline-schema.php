<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\Schema\Migration\MigrationConsole;

require __DIR__ . '/vendor/autoload.php';

foreach (['ultra/dbal', 'doctrine/dbal', 'ultra/postgres'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException("Offline generation unexpectedly installed {$package}.");
    }
}

$definition = __DIR__ . '/schema.php';
file_put_contents($definition, <<<'DEFINITION'
    <?php
    use Ultra\Schema\ColumnDefinition;
    use Ultra\Schema\SchemaDefinition;
    use Ultra\Schema\TableDefinition;

    return new SchemaDefinition([new TableDefinition(
        'documents',
        columns: [new ColumnDefinition('id', type: 'integer')],
        primaryKey: ['id'],
    )]);
    DEFINITION);
$history = __DIR__ . '/history';
$console = MigrationConsole::create();
$generate = new CommandTester($console->find('generate'));
$generate->execute(['schema' => $definition, 'history-directory' => $history, 'name' => 'create-documents']);
$validate = new CommandTester($console->find('validate'));
if (
    !is_file($history . '/000001-create-documents/migration.sql')
    || 0 !== $validate->execute(['history-directory' => $history])
) {
    throw new LogicException('Expected a valid migration history.');
}

echo "Consumer smoke passed.\n";
