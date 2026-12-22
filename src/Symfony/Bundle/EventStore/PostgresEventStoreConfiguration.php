<?php

declare(strict_types=1);

namespace Ultra\SymfonyBundle\EventStore;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\EventStore\EventStore;
use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\SharedExclusiveLockStrategy;
use Ultra\EventStore_Postgres\PostgresEventStoreArray;
use Ultra\EventStore_Postgres\PostgresEventStoreArraySchema;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreSchema;

/** @internal */
final class PostgresEventStoreConfiguration
{
    private const string PREFIX = '.ultra.event_store.postgres.table_prefix';
    private const string STORE = 'ultra.event_store.postgres.store';
    private const string SCHEMA = 'ultra.event_store.postgres.schema';
    private const string STRATEGY = 'ultra.event_store.postgres.lock_strategy';

    private const array VARIANTS = [
        'array' => [PostgresEventStoreArray::class, PostgresEventStoreArraySchema::class],
        'query-streams' => [PostgresEventStoreQueryStreams::class, PostgresEventStoreQueryStreamsSchema::class],
    ];

    private const array STRATEGIES = [
        'shared-exclusive' => SharedExclusiveLockStrategy::class,
        'bucket' => BucketLockStrategy::class,
    ];

    public static function configure(DefinitionConfigurator $definition): void
    {
        $postgres = $definition
            ->rootNode()
            ->children()
            ->arrayNode('event_store')
            ->children()
            ->arrayNode('postgres')
            ->children();
        $postgres->enumNode('variant')->values(array_keys(self::VARIANTS))->defaultValue('array');
        $postgres->arrayNode('scope_keys')->scalarPrototype()->cannotBeEmpty();
        $postgres->scalarNode('connection')->defaultValue('database_connection')->cannotBeEmpty();
        $postgres->scalarNode('table_prefix')->defaultValue(PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX);
        $postgres->scalarNode('lock_strategy')->defaultValue('bucket')->cannotBeEmpty();
    }

    /** @param array<array-key, mixed> $config */
    public static function load(array $config, ContainerBuilder $container): void
    {
        $variant = $config['variant'] ?? null;
        $connection = $config['connection'] ?? null;
        $prefix = $config['table_prefix'] ?? null;
        $strategy = $config['lock_strategy'] ?? null;
        if (
            !is_string($variant)
            || !isset(self::VARIANTS[$variant])
            || !is_string($connection)
            || !is_string($prefix)
            || !is_string($strategy)
        ) {
            throw new \InvalidArgumentException('Invalid PostgreSQL Event Store configuration.');
        }

        [$storeClass, $schemaClass] = self::VARIANTS[$variant];
        $container->setParameter(self::PREFIX, $prefix);
        $prefix = '%' . self::PREFIX . '%';

        if (isset(self::STRATEGIES[$strategy])) {
            $container->register(self::STRATEGY, self::STRATEGIES[$strategy]);
            $strategy = self::STRATEGY;
        }
        $lockStrategy = new Reference($strategy);

        $store = $container
            ->register(self::STORE, $storeClass)
            ->setArguments([
                new Reference($connection),
                $prefix,
                '$lockStrategy' => $lockStrategy,
            ]);
        $scopeKeys = $config['scope_keys'] ?? [];
        if ([] !== $scopeKeys) {
            if (
                'query-streams' === $variant
                || !is_array($scopeKeys)
                || !array_all($scopeKeys, static fn(mixed $key): bool => is_string($key))
            ) {
                throw new \InvalidArgumentException('scope_keys requires a list of identifier names for array.');
            }
            $store->setArgument('$scopeKeys', array_values($scopeKeys));
        }
        $container->setAlias(EventStore::class, self::STORE);
        $container
            ->register(self::SCHEMA, $schemaClass)
            ->setArguments([$prefix, $lockStrategy])
            ->addTag('ultra.schema.fragment', ['method' => 'definition']);
    }
}
