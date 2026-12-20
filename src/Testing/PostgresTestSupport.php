<?php

declare(strict_types=1);

namespace Ultra\Testing;

use Doctrine\DBAL\Connection;
use Ultra\EventStore\EventStore;
use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\SharedExclusiveLockStrategy;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\EventStore_Postgres\PostgresEventStoreHStoreSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreSchemaDefinition;
use Ultra\Postgres\Session as SqlConnection;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;
use Ultra\Postgres_Doctrine\Driver;

final class PostgresTestSupport
{
    /** Traced fixtures need Doctrine middleware. Other Ultra driver sessions exercise native pipelines. */
    public static function sql(Connection $connection): SqlConnection
    {
        if (
            Driver::class === PostgresConnectionSupport::driverName($connection)
            && [] === $connection->getConfiguration()->getMiddlewares()
        ) {
            return new DoctrineConnection($connection, pipelineSize: \Ultra\Postgres\Connection::DEFAULT_PIPELINE_SIZE);
        }

        return new DoctrineConnection($connection);
    }

    public static function store(Connection $connection, string $tablePrefix): PostgresEventStoreHStore
    {
        return new PostgresEventStoreHStore(connection: self::sql($connection), tablePrefix: $tablePrefix);
    }

    public static function schema(string $tablePrefix): PostgresEventStoreHStoreSchema
    {
        return new PostgresEventStoreHStoreSchema($tablePrefix);
    }

    /**
     * @return list<string>
     */
    public static function supportedImplementations(): array
    {
        return ['hstore', 'query-streams'];
    }

    /**
     * @return list<string>
     */
    public static function supportedLockStrategies(): array
    {
        return ['shared-exclusive', 'bucket'];
    }

    public static function lockStrategy(string $lockStrategy): LockStrategy
    {
        return match (strtolower(trim($lockStrategy))) {
            'shared-exclusive' => new SharedExclusiveLockStrategy(),
            'bucket' => new BucketLockStrategy(),
            default => throw new \InvalidArgumentException(sprintf(
                'Unsupported Postgres event store lock strategy "%s". Expected one of: %s.',
                $lockStrategy,
                implode(', ', self::supportedLockStrategies()),
            )),
        };
    }

    /**
     * @return PostgresEventStoreHStore|PostgresEventStoreQueryStreams
     */
    public static function storeForImplementation(
        Connection|SqlConnection $connection,
        string $tablePrefix,
        string $implementation,
        string $lockStrategy = 'bucket',
    ): EventStore {
        $strategy = self::lockStrategy($lockStrategy);
        $sql = $connection instanceof Connection ? self::sql($connection) : $connection;

        return match ($implementation) {
            'hstore' => new PostgresEventStoreHStore(
                connection: $sql,
                tablePrefix: $tablePrefix,
                lockStrategy: $strategy,
            ),
            'query-streams' => new PostgresEventStoreQueryStreams(
                connection: $sql,
                tablePrefix: $tablePrefix,
                lockStrategy: $strategy,
            ),
            default => throw new \InvalidArgumentException(sprintf(
                'Unsupported Postgres event store implementation "%s". Expected one of: hstore, query-streams.',
                $implementation,
            )),
        };
    }

    public static function schemaForImplementation(
        string $tablePrefix,
        string $implementation,
        string $lockStrategy = 'bucket',
    ): PostgresEventStoreSchemaDefinition {
        $strategy = self::lockStrategy($lockStrategy);

        return match ($implementation) {
            'hstore' => new PostgresEventStoreHStoreSchema($tablePrefix, $strategy),
            'query-streams' => new PostgresEventStoreQueryStreamsSchema($tablePrefix, $strategy),
            default => throw new \InvalidArgumentException(sprintf(
                'Unsupported Postgres event store implementation "%s". Expected one of: hstore, query-streams.',
                $implementation,
            )),
        };
    }

    public static function uniquePrefix(): string
    {
        return 'ultra_event_store_' . bin2hex(random_bytes(4)) . '_';
    }
}
