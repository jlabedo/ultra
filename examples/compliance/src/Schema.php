<?php

declare(strict_types=1);

namespace ComplianceExample;

use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;

final class Schema
{
    public static function install(Connection $connection): void
    {
        $mappedTables = new SchemaReconciler()->reconcile(new SchemaDefinition([]), ComplianceSchema::definition());

        foreach ([
            ...new PostgresEventStoreQueryStreamsSchema()->createStatements(),
            ...new PostgresCacheRefreshSchema()->createStatements(),
            ...new PostgresAsyncQueueSchema()->createStatements(),
            ...new PostgresSqlGenerator()->generate($mappedTables),
        ] as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
