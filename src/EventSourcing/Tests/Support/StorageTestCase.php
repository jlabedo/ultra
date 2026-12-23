<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests\Support;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;

abstract class StorageTestCase extends EventStoreTestCase
{
    /** @var list<array{Connection, list<string>, bool}> */
    private array $databases = [];

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'memory' => ['memory'];
        yield from self::postgresBackends();
    }

    /** @return iterable<string, array{string}> */
    public static function postgresBackends(): iterable
    {
        yield 'array' => ['array'];
        yield 'query-streams' => ['query-streams'];
    }

    protected function fixture(
        string $backend,
        ?Configuration $configuration = null,
        int $defaultBatchSize = InMemoryEventStore::DEFAULT_BATCH_SIZE,
    ): EventStoreFixture {
        if ('memory' === $backend) {
            return new EventStoreFixture(new InMemoryEventStore(defaultBatchSize: $defaultBatchSize));
        }

        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run Postgres event-store integration tests.');
        }

        $dedicated = null !== $configuration;
        $connection = $dedicated
            ? PostgresConnectionSupport::connection($dsn, $configuration)
            : PostgresConnectionSupport::sharedConnection($dsn);
        $prefix = PostgresTestSupport::uniquePrefix();
        $schema = PostgresTestSupport::schemaForImplementation($prefix, $backend);
        $this->databases[] = [$connection, $schema->dropStatements(), $dedicated];
        foreach ($schema->createStatements() as $statement) {
            $connection->executeStatement($statement);
        }

        return new EventStoreFixture(
            PostgresTestSupport::storeForImplementation(
                $connection,
                $prefix,
                $backend,
                defaultBatchSize: $defaultBatchSize,
            ),
            $connection,
            $prefix,
        );
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->databases) as [$connection, $dropStatements, $dedicated]) {
            try {
                PostgresConnectionSupport::resetSharedConnection($connection);
                foreach ($dropStatements as $statement) {
                    $connection->executeStatement($statement);
                }
            } finally {
                if ($dedicated) {
                    $connection->close();
                }
            }
        }
        $this->databases = [];
        parent::tearDown();
    }
}
