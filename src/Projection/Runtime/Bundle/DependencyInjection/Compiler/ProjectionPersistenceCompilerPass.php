<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;
use Ultra\UnitOfWork\TagNames as UnitOfWorkTags;
use Ultra\UnitOfWork\TransactionalUnitOfWorkRunner;

/** @internal Checks references once Symfony has resolved autowiring, aliases and decorators. */
final class ProjectionPersistenceCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $services = [
            TransactionManager::class => [DbalTransactionManager::class],
            ProjectionImplementationInterface::class => [PostgresProjectionImplementation::class],
            ProjectingEventStore::class . '.inner' => [
                PostgresEventStoreQueryStreams::class,
                PostgresEventStoreHStore::class,
            ],
        ];
        foreach (array_keys($container->findTaggedServiceIds(TagNames::CONNECTION_PROVIDER)) as $provider) {
            $services[$provider] = [];
        }
        if (
            $container->has(TransactionalUnitOfWorkRunner::class)
            && [] !== $container->findTaggedServiceIds(TagNames::PROJECTION)
        ) {
            foreach (array_keys($container->findTaggedServiceIds(UnitOfWorkTags::UNIT_OF_WORK)) as $id) {
                $participant = $container->getDefinition($id);
                foreach ($participant->getTag(UnitOfWorkTags::DBAL_CONNECTION_PROVIDER) as $provider) {
                    if (!is_string($provider['service'] ?? null)) {
                        throw new \LogicException(sprintf(
                            'Participant "%s" must name its DBAL connection provider.',
                            $id,
                        ));
                    }
                    $services[$provider['service']] = [];
                }
            }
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
