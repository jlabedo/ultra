<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use MappedTableSymfonyExample\WorkshopRegistration;
use MappedTableSymfonyExample\WorkshopSchema;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\QueryGuardDefinition;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

$container = new ContainerBuilder();

new UnitOfWorkExtension()->build($container);
new SchemaExtension()->build($container);
$capacityGuard = new QueryGuardDefinition(WorkshopRegistration::CAPACITY_GUARD, [
    new QueryGuardDependency(WorkshopSchema::RESERVATIONS, 'workshop_id', ['seats']),
]);
new MappedTableExtension(queryGuards: [$capacityGuard])->build($container);

$container->register(Connection::class)->setSynthetic(true)->setPublic(true);
$container->register(DoctrineConnection::class)->setArguments([new Reference(Connection::class)]);
$container
    ->register(MappedTableAdapter::class, PostgresMappedTableAdapter::class)
    ->setArguments([new Reference(DoctrineConnection::class)]);
$container
    ->register(TransactionManager::class, DbalTransactionManager::class)
    ->setArguments([new Reference(Connection::class), TransactionIsolationLevel::READ_COMMITTED]);

$container->register(WorkshopSchema::class)->setAutoconfigured(true);
$container->register(WorkshopRegistration::class)->setAutowired(true)->setPublic(true);
$container->getDefinition(UnitOfWork::class)->setPublic(true);

return $container;
