<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Tracking\PendingKey;

require __DIR__ . '/vendor/autoload.php';

foreach (InstalledVersions::getInstalledPackages() as $package) {
    if (str_starts_with($package, 'symfony/')) {
        throw new LogicException(sprintf('The Coordination runtime must install without %s.', $package));
    }
}

$tracker = new InMemoryDirtyKeyTracker();
$tracker->bump('report', 'scope');
$worker = new RefreshWorker($tracker, new InMemoryRefreshPublication());
$result = $worker->runPending(
    static fn(PendingKey $key): RefreshStep => new RefreshStep(static function (): void {}, $key->counter),
);
if (1 !== $result->publishedSteps || [] !== $tracker->pending()) {
    throw new LogicException('Expected the standalone refresh worker to publish and acknowledge the dirty key.');
}

echo "Consumer smoke passed.\n";
