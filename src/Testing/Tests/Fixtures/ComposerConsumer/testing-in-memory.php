<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MessageContextPropagator;
use Ultra\MessageHandling\MessageContextPropagatorInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\DecisionAspect;
use Ultra\StatefulMessageHandling\StatefulMessageHandlingExtension;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

require __DIR__ . '/vendor/autoload.php';

foreach (['ultra/state-store', 'symfony/config', 'symfony/http-kernel'] as $package) {
    if (InstalledVersions::isInstalled($package)) {
        throw new LogicException('In-memory test services must install without ' . $package . '.');
    }
}

$boot = static function (ContainerExtension $extension): ContainerBuilder {
    $container = new ContainerBuilder();
    $extension->build($container);
    new UnitOfWorkExtension()->build($container);
    new QueueExtension()->build($container);
    new StatefulMessageHandlingExtension()->build($container);
    $container->register(MessageContextPropagatorInterface::class, MessageContextPropagator::class);
    $container->setAlias('test.decision', DecisionAspect::class)->setPublic(true);
    $container->setAlias('test.event_store', EventStore::class)->setPublic(true);
    $container->getDefinition(UnitOfWork::class)->setPublic(true);
    $container->compile();
    $container->get('test.decision');
    if ($container->get(QueueWorker::class)->processOne()) {
        throw new LogicException('The standalone queue should be empty.');
    }

    return $container;
};

InMemoryTestBundle::startStorage();
try {
    $bundle = new InMemoryTestBundle();
    $app = $boot($bundle);
    $app->get(UnitOfWork::class)->run(static fn() => $app->get('test.event_store')->append([
        new Event('consumer.created', ['name' => 'sample'], ['consumer' => 'sample']),
    ]));
    $events = $boot($bundle)->get('test.event_store')->load(StreamQuery::all())->await()->events;
    if (1 !== count($events) || ['name' => 'sample'] !== $events[0]->payload) {
        throw new LogicException('Expected the compiled container to reuse the in-memory event store.');
    }
} finally {
    InMemoryTestBundle::endStorage();
}

echo "Consumer smoke passed.\n";
