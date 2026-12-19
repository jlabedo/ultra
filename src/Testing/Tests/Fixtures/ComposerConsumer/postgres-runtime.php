<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;

require __DIR__ . '/vendor/autoload.php';

foreach (['ultra/in-memory-storage', 'ultra/message-handling-postgres-queue'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException('The PostgreSQL runtime must install without ' . $package . '.');
    }
}

$container = new ContainerBuilder();
new ProjectionExtension()->build($container);
$container->register(Connection::class)->setSynthetic(true)->setPublic(true);
$connection = new Reference(Connection::class);
$container->register(DoctrineConnection::class)->setArguments([$connection]);
$container
    ->register(EventStore::class, PostgresEventStoreHStore::class)
    ->setArguments([new Reference(DoctrineConnection::class)])
    ->setPublic(true);
$container
    ->register(ProjectionImplementationInterface::class, PostgresProjectionImplementation::class)
    ->setArguments([new Reference(DoctrineConnection::class)]);
$container->register(TransactionManager::class, DbalTransactionManager::class)->setArguments([$connection]);
$container->register(UltraNormalizer::class)->setArgument('$allowRuntimeGeneration', false);
$container->compile();

$db = DriverManager::getConnection(['driver' => 'pdo_pgsql']);
$container->set(Connection::class, $db);
$events = $container->get(EventStore::class);
if (!$events instanceof EventStore || [] !== $events->load(StreamQuery::none())->events) {
    throw new LogicException('The compiled PostgreSQL Event Store must support an empty query.');
}
$container->get(RefreshWorker::class);

echo "Consumer smoke passed.\n";
