<?php

declare(strict_types=1);

namespace Ultra\SymfonyBundle\Projection;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;

/** @internal */
final class PostgresProjectionConfiguration
{
    private const string IMPLEMENTATION = 'ultra.projection.postgres.implementation';
    private const string TRANSACTION_MANAGER = 'ultra.projection.postgres.transaction_manager';

    public static function configure(DefinitionConfigurator $definition): void
    {
        $postgres = $definition
            ->rootNode()
            ->children()
            ->arrayNode('projection')
            ->children()
            ->arrayNode('postgres')
            ->children();
        $postgres->scalarNode('connection')->defaultValue('database_connection')->cannotBeEmpty();
    }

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
