<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\Dbal_Postgres\Connection;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\Postgres\Connection as Client;

require __DIR__ . '/vendor/autoload.php';

if (InstalledVersions::isInstalled('doctrine/dbal') || InstalledVersions::isInstalled('ultra/postgres-dbal')) {
    throw new LogicException('The standalone event store must work without Doctrine.');
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
}

$db = new Connection(new Client($dsn));
$prefix = 'journal_' . bin2hex(random_bytes(5)) . '_';
$schema = new PostgresEventStoreQueryStreamsSchema($prefix);
$store = new PostgresEventStoreQueryStreams($db, $prefix);
$query = StreamQuery::forStream(new DomainIdentifier('course', '42'));
$event = new Event('created', ['title' => 'Workshop'], ['course' => '42']);
try {
    foreach ($schema->createStatements() as $statement) {
        $db->execute($statement)->await();
    }
    $empty = $store->load($query)->appendCondition();
    $store->append([$event], $empty);
    try {
        $store->append([$event], $empty);
        throw new LogicException('A stale condition allowed another append.');
    } catch (ConcurrencyException) {
        if ($db->transactions()->isTransactionActive()) {
            throw new LogicException('Standalone failure left an open transaction.');
        }
    }
    $page = $store->load($query);
    if ([1] !== $page->sequences || $event->payload !== $page->events[0]->payload) {
        throw new LogicException('Expected exactly one event in the journal.');
    }
} finally {
    foreach ($schema->dropStatements() as $statement) {
        $db->execute($statement)->await();
    }
}

echo "Consumer smoke passed.\n";
