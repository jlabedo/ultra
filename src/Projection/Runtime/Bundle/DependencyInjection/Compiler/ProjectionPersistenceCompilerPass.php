<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\Dbal_Doctrine\TransactionManager as DoctrineTransactionManager;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\Postgres_DBAL\Pipeline;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\TransactionManager;

/** @internal Checks references once Symfony has resolved autowiring, aliases and decorators. */
final class ProjectionPersistenceCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $services = [
            TransactionManager::class => [DoctrineTransactionManager::class],
            ProjectionImplementationInterface::class => [PostgresProjectionImplementation::class],
            ProjectingEventStore::class . '.inner' => [
                PostgresEventStoreQueryStreams::class,
                PostgresEventStoreHStore::class,
            ],
        ];
        foreach (array_keys($container->findTaggedServiceIds('ultra.transaction.connection_provider')) as $provider) {
            $services[$provider] = [];
        }
        $firstConnection = null;
        $firstService = null;
        foreach ($services as $id => $classes) {
            if (!$container->has($id)) {
                continue;
            }
            $definition = $container->findDefinition($id);
            if (
                null !== $definition->getFactory()
                || [] !== $classes && !in_array($definition->getClass(), $classes, true)
            ) {
                continue;
            }
            $reference = $definition->getArguments()[0] ?? null;
            if (!$reference instanceof Reference || !$container->has((string) $reference)) {
                continue;
            }

            $connection = $container->findDefinition((string) $reference);
            // Both the sequential adapter and Pipeline::connection() borrow a Doctrine session.
            $owner = $connection;
            $factory = $connection->getFactory();
            if (is_array($factory) && 'connection' === $factory[1] && $factory[0] instanceof Reference) {
                $provider = $container->findDefinition((string) $factory[0]);
                if (Pipeline::class === $provider->getClass()) {
                    $owner = $provider;
                }
            }
            if ($owner !== $connection || DoctrineConnection::class === $connection->getClass()) {
                $wrapped = $owner->getArguments()[0] ?? null;
                if (!$wrapped instanceof Reference || !$container->has((string) $wrapped)) {
                    throw new \LogicException('The Doctrine adapter needs a shared connection service.');
                }
                $connection = $container->findDefinition((string) $wrapped);
            }
            if (!$connection->isShared()) {
                throw new \LogicException(sprintf(
                    'PostgreSQL projection persistence needs a shared connection service, got "%s" for "%s".',
                    (string) $reference,
                    $id,
                ));
            }
            if (null !== $firstConnection && $firstConnection !== $connection) {
                throw new \LogicException(sprintf(
                    'PostgreSQL projection persistence requires the same connection for "%s" and "%s".',
                    $firstService,
                    $id,
                ));
            }
            $firstConnection ??= $connection;
            $firstService ??= $id;
        }
    }
}
