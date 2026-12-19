<?php

declare(strict_types=1);

namespace Ultra\SymfonyBundle\MessageHandling;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Dbal\Connection;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;

/** @internal */
final class PostgresAsyncQueueConfiguration
{
    public static function configure(DefinitionConfigurator $definition): void
    {
        $postgres = $definition
            ->rootNode()
            ->children()
            ->arrayNode('async_queue')
            ->children()
            ->arrayNode('postgres')
            ->children();
        $postgres->scalarNode('connection')->defaultValue(Connection::class)->cannotBeEmpty();
        $postgres->scalarNode('table_prefix')->defaultValue(PostgresAsyncQueue::DEFAULT_TABLE_PREFIX);
    }

    /** @param array<array-key, mixed> $config */
    public static function load(array $config, ContainerBuilder $container): void
    {
        $prefix = $config['table_prefix'] ?? null;
        $connection = $config['connection'] ?? null;
        if (!is_string($prefix) || !is_string($connection)) {
            throw new \InvalidArgumentException('Invalid PostgreSQL async queue configuration.');
        }

        new PostgresQueueStorage($connection, $prefix)->build($container);
    }
}
