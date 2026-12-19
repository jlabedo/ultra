<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Dbal\Connection;
use Ultra\Dbal\Pipeline;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\Postgres\Connection as Client;
use Ultra\Transaction\TransactionManager;

require __DIR__ . '/vendor/autoload.php';

final readonly class ConsumerRecord
{
    public function __construct(
        public string $id,
        public int $count,
    ) {}
}

function verify(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$normalizer = new Ultra\Mapper\UltraNormalizer(__DIR__ . '/normalizer-cache', 'ConsumerGenerated');
$record = new ConsumerRecord('sample', 3);
$scalar = $normalizer->toScalar($record);
verify(['id' => 'sample', 'count' => 3] === $scalar, 'Compiled normalization failed.');
verify($normalizer->fromScalar($scalar, ConsumerRecord::class) == $record, 'Compiled denormalization failed.');

$bundle = new Ultra\SymfonyBundle\UltraBundle();
$container = new Symfony\Component\DependencyInjection\ContainerBuilder();
$container->setParameter('kernel.build_dir', __DIR__ . '/container-build');
$bundle->build($container);
verify($container->hasDefinition(Ultra\Mapper\UltraNormalizer::class), 'Mapper service missing.');
verify($container->hasDefinition(Ultra\StateStore\StateStore::class), 'StateStore service missing.');
verify(
    class_exists(Ultra\Projection_Postgres\RegisterProjectionCommand::class),
    'Projection registration command missing.',
);
verify(class_exists(Ultra\MessageHandling\Command\DrainQueueCommand::class), 'Queue drain command missing.');
verify(class_exists(Ultra\EventStore_Postgres\PostgresEventStoreHStore::class), 'PostgreSQL event store missing.');
verify(class_exists(Ultra\StateStore\StateStore::class), 'StateStore missing.');

verify(!InstalledVersions::isInstalled('phpunit/phpunit'), 'Development tools were installed.');
foreach (['doctrine/dbal', 'ultra/dbal-doctrine', 'ultra/postgres-dbal', 'ultra/testing-postgres'] as $package) {
    verify(!InstalledVersions::isInstalled($package), 'Unexpected package provided by Ultra: ' . $package);
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
verify(false !== $dsn && '' !== $dsn, 'Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
$container->registerExtension($bundle->getContainerExtension());
$container->register(Client::class)->setArguments([$dsn]);
$container
    ->register(Connection::class, NativeConnection::class)
    ->setArguments([new Reference(Client::class)])
    ->setPublic(true);
$container->loadFromExtension('ultra', [
    'event_store' => ['postgres' => []],
    'projection' => ['postgres' => []],
]);
$container->setAlias('app.transactions', TransactionManager::class)->setPublic(true);
$container->compile();
$db = $container->get(Connection::class);
$transactions = $container->get('app.transactions');
$transactions->transactional(static function () use ($db): void {
    $db->pipeline(static function (Pipeline $pipe): void {
        $pipe->execute('CREATE TEMP TABLE documents (id integer PRIMARY KEY)');
        $insert = Ultra\Sql\sql('INSERT INTO documents VALUES ({id})', id: 42);
        $pipe->execute($insert->sql, $insert->params);
    });
});
verify(42 === $db->query('SELECT id FROM documents')->fetchOne(), 'Native pipeline did not commit.');

echo "Consumer smoke passed.\n";
