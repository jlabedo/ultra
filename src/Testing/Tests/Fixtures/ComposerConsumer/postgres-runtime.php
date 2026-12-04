<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;

require __DIR__ . '/vendor/autoload.php';

if (InstalledVersions::isInstalled('ultra/in-memory-storage')) {
    throw new LogicException('The PostgreSQL runtime must install without in-memory storage.');
}

$container = new ContainerBuilder();
new QueueExtension()->build($container);
new PostgresQueueStorage(Connection::class)->build($container);
new ProjectionExtension()->build($container);
$container->register(Connection::class)->setSynthetic(true)->setPublic(true);
$connection = new Reference(Connection::class);
$container->register(EventStore::class, PostgresEventStoreHStore::class)->setArguments([$connection])->setPublic(true);
$container
    ->register(ProjectionImplementationInterface::class, PostgresProjectionImplementation::class)
    ->setArguments([$connection]);
$container->register(TransactionManager::class, DbalTransactionManager::class)->setArguments([$connection]);
$container->getDefinition(ProjectionRebuilder::class)->setPublic(true);
$container->register(UltraNormalizer::class)->setArgument('$allowRuntimeGeneration', false);
$container->compile();

$db = DriverManager::getConnection(['driver' => 'pdo_pgsql']);
$container->set(Connection::class, $db);
$events = $container->get(EventStore::class);
if (!$events instanceof EventStore || [] !== $events->load(StreamQuery::none())->events) {
    throw new LogicException('The compiled PostgreSQL Event Store must support an empty query.');
}
$container->get(ProjectionRebuilder::class);
new PostgresAsyncQueue($db, new MapperAsyncEnvelopeCodec(new UltraNormalizer(__DIR__ . '/normalizer-cache')));

echo "Consumer smoke passed.\n";
