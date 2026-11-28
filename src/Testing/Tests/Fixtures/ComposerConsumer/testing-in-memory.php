<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\Testing\InMemory\InMemoryTestSession;

require __DIR__ . '/vendor/autoload.php';

if (InstalledVersions::isInstalled('symfony/config') || InstalledVersions::isInstalled('symfony/http-kernel')) {
    throw new LogicException('In-memory test services must install without Symfony Config or HttpKernel.');
}

$eventStore = static function (ContainerExtension $extension): EventStore {
    $container = new ContainerBuilder();
    $extension->build($container);
    $container->setAlias('test.event_store', EventStore::class)->setPublic(true);
    $container->compile();

    return $container->get('test.event_store');
};

InMemoryTestSession::start();
try {
    $bundle = new InMemoryTestBundle();
    $eventStore($bundle)->append([new Event('consumer.created', ['name' => 'sample'], ['consumer' => 'sample'])]);
    $events = $eventStore($bundle)->load(StreamQuery::all())->events;
    if (1 !== count($events) || ['name' => 'sample'] !== $events[0]->payload) {
        throw new LogicException('Expected the compiled container to reuse the in-memory event store.');
    }
} finally {
    InMemoryTestSession::end();
}

echo "Consumer smoke passed.\n";
