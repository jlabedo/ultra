<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\Schema\SchemaDefinition;

/**
 * Generates the PostgreSQL DDL required by `PostgresEventStoreArray`.
 */
final readonly class PostgresEventStoreArraySchema implements PostgresEventStoreSchemaDefinition
{
    public function __construct(
        private string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        private LockStrategy $lockStrategy = new BucketLockStrategy(),
    ) {}

    public function definition(): SchemaDefinition
    {
        return new PostgresEventStoreSchema($this->tablePrefix, $this->lockStrategy, queryStreams: false)->definition();
    }

    /** @return list<string> */
    public function createStatements(): array
    {
        return new PostgresEventStoreSchema(
            $this->tablePrefix,
            $this->lockStrategy,
            queryStreams: false,
        )->createStatements();
    }

    /**
     * Statements needed to tear down the schema created by `createStatements()`.
     *
     * @return list<string>
     */
    public function dropStatements(): array
    {
        return [
            ...$this->lockStrategy->dropStatements($this->tablePrefix),
            sprintf('DROP TABLE IF EXISTS %sevents', $this->tablePrefix),
        ];
    }
}
