<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Coordination\Attribute\MaterializedView;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Symfony\CoordinationExtension;
use Ultra\Coordination\Tracking\PendingKey;

require __DIR__ . '/vendor/autoload.php';

foreach ([
    'symfony/config',
    'symfony/console',
    'symfony/http-kernel',
    'ultra/projection',
    'ultra/symfony-bundle',
] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException(sprintf('Coordination must compile without %s.', $package));
    }
}

#[MaterializedView('report')]
final class ReportRefresh implements RefreshHandler
{
    public function prepare(PendingKey $key): RefreshStep
    {
        return new RefreshStep(static function (): void {}, $key->counter);
    }
}

$container = new ContainerBuilder();
new CoordinationExtension()->build($container);
$container->register(ReportRefresh::class, ReportRefresh::class)->setAutoconfigured(true);
$container->register(InMemoryDirtyKeyTracker::class)->setPublic(true);
$container->register(InMemoryRefreshPublication::class);
$container
    ->register(RefreshWorker::class)
    ->setArguments([
        new Reference(InMemoryDirtyKeyTracker::class),
        new Reference(InMemoryRefreshPublication::class),
    ]);
$container->setAlias('app.read_model_coordinator', ReadModelCoordinator::class)->setPublic(true);
$container->compile();

$dirty = $container->get(InMemoryDirtyKeyTracker::class);
$dirty->bump('report', 'scope');
$coordinator = $container->get('app.read_model_coordinator');
if (['report' => MaintenanceResult::Progressed] !== $coordinator->run('worker') || [] !== $dirty->pending()) {
    throw new LogicException('Expected the compiled coordinator to execute the declared view.');
}

echo "Consumer smoke passed.\n";
