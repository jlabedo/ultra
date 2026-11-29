<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Transaction\TransactionManager;

/** @internal Supplies the shared default after the application and bundle configuration has loaded. */
final class TransactionManagerDefaultsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(TransactionManager::class)) {
            $container->register(TransactionManager::class, NoTransactionManager::class);
        }
    }
}
