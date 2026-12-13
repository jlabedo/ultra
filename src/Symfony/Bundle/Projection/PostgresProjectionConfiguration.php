<?php

declare(strict_types=1);

namespace Ultra\SymfonyBundle\Projection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;

/** @internal */
final class PostgresProjectionConfiguration
{
    private const string IMPLEMENTATION = 'ultra.projection.postgres.implementation';
    private const string TRANSACTION_MANAGER = 'ultra.projection.postgres.transaction_manager';

    /** @param array<array-key, mixed> $config */
    public static function load(array $config, ContainerBuilder $container): void
    {
        $connection = $config['connection'] ?? null;
        if (!is_string($connection)) {
            throw new \InvalidArgumentException('Invalid PostgreSQL projection configuration.');
        }

        $container
            ->register(self::IMPLEMENTATION, PostgresProjectionImplementation::class)
            ->setAutowired(true)
            ->setArguments([new Reference($connection)]);
        $container->setAlias(ProjectionImplementationInterface::class, self::IMPLEMENTATION);
        $container
            ->register(self::TRANSACTION_MANAGER, DbalTransactionManager::class)
            ->setArguments([new Reference($connection)]);
        $container->setAlias(TransactionManager::class, self::TRANSACTION_MANAGER);
    }
}
