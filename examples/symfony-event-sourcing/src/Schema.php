<?php

declare(strict_types=1);

namespace App;

use App\Projection\OrderSummarySchema;
use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;

final readonly class Schema
{
    public function __construct(
        private Connection $connection,
    ) {}

    /** Creates the example schema once, in a fresh database or PostgreSQL schema. */
    public function create(): void
    {
        $this->connection->transactional(function (): void {
            $orderSummary = new SchemaReconciler()->reconcile(
                new SchemaDefinition([]),
                OrderSummarySchema::definition(),
            );
            $statements = [
                ...new PostgresEventStoreQueryStreamsSchema()->createStatements(),
                ...new PostgresCacheRefreshSchema()->createStatements(),
                ...new PostgresAsyncQueueSchema()->createStatements(),
                ...new PostgresSqlGenerator()->generate($orderSummary),
            ];
            foreach ($statements as $statement) {
                $this->connection->executeStatement($statement);
            }
        });
    }
}
