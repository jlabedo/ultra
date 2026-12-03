<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Symfony\CoordinationExtension;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;

require __DIR__ . '/vendor/autoload.php';

foreach (['symfony/console', 'symfony/http-kernel', 'ultra/symfony-bundle'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException(sprintf('Projection and Coordination must assemble without %s.', $package));
    }
}

#[Projection('report_source', partitionBy: 'account')]
final class ReportSource {}

$container = new ContainerBuilder();
new ProjectionExtension()->build($container);
new CoordinationExtension()->build($container);
$container->register(EventStore::class, InMemoryEventStore::class);
$container->register(ProjectionImplementationInterface::class, InMemoryProjectionImplementation::class);
$container->register(UltraNormalizer::class)->setArgument('$allowRuntimeGeneration', false);
$container->register(ReportSource::class, ReportSource::class)->setAutoconfigured(true);
$container->setAlias('app.read_model_coordinator', ReadModelCoordinator::class)->setPublic(true);
$container->compile();

$coordinator = $container->get('app.read_model_coordinator');
if (['ultra.projections' => MaintenanceResult::Idle] !== $coordinator->run('worker')) {
    throw new LogicException('Expected the compiled coordinator to run the projection group.');
}

echo "Consumer smoke passed.\n";
