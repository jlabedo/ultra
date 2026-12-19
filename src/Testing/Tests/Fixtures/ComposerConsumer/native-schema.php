<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Dbal\Connection;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\Postgres\Connection as Client;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\Migration\MigrationGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\SymfonyBundle\UltraBundle;

require __DIR__ . '/vendor/autoload.php';

if (InstalledVersions::isInstalled('doctrine/dbal') || InstalledVersions::isInstalled('ultra/postgres-dbal')) {
    throw new LogicException('Native migrations must work without Doctrine.');
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
}

$schema = 'native_schema_' . bin2hex(random_bytes(6));
$container = new ContainerBuilder();
$bundle = new UltraBundle();
$bundle->build($container);
$container->registerExtension($bundle->getContainerExtension());
$container->addCompilerPass(new AddConsoleCommandPass());
$container->setParameter('kernel.project_dir', __DIR__);
$container->register(Connection::class, NativeConnection::class)->setSynthetic(true)->setPublic(true);
$container->loadFromExtension('ultra', ['schema' => ['metadata_table' => $schema . '.journal']]);
$container->compile();
$commands = $container->get('console.command_loader');
$migrate = new CommandTester($commands->get('ultra:schema:migrate'));
$status = new CommandTester($commands->get('ultra:schema:status'));
$definition = new SchemaDefinition([new TableDefinition(
    'documents',
    columns: [new ColumnDefinition('id', type: 'integer')],
    primaryKey: ['id'],
)]);
new MigrationGenerator(__DIR__ . '/migrations/schema')->generate($definition, 'create-documents');

$db = new NativeConnection(new Client($dsn));
$container->set(Connection::class, $db);
$db->execute('CREATE SCHEMA ' . $schema);
try {
    $db->execute('SET search_path TO ' . $schema)->await();
    $status->execute([]);
    if (
        !str_contains($status->getDisplay(), 'Pending')
        || null !== $db->query("SELECT to_regclass('journal')")->await()->fetchOne()
    ) {
        throw new LogicException('Reading pending migrations must leave the database untouched.');
    }
    $migrate->execute([]);
    $migrate->execute([]);
    $status->execute([]);
    if (
        !str_contains($status->getDisplay(), '000001-create-documents  Applied')
        || !str_contains($migrate->getDisplay(), 'No pending migrations.')
        || 'documents' !== $db->query("SELECT to_regclass('documents')::text")->await()->fetchOne()
        || 1 !== $db->query('SELECT count(*) FROM journal')->await()->fetchOne()
    ) {
        throw new LogicException('The migration and its journal entry must commit exactly once.');
    }
} finally {
    $db->execute('DROP SCHEMA ' . $schema . ' CASCADE')->await();
}

echo "Consumer smoke passed.\n";
