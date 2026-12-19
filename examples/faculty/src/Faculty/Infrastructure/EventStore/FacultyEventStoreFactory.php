<?php

declare(strict_types=1);

namespace App\Faculty\Infrastructure\EventStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\InMemory\InMemoryStorage;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalDataStorage;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;

final readonly class FacultyEventStoreFactory
{
    public const DEFAULT_TABLE_PREFIX = 'faculty_';

    public function __construct(
        private InMemoryStorage $storage,
        private ?Connection $connection = null,
        private string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
    ) {}

    public function create(): EventStore
    {
        if (!$this->shouldUsePostgres()) {
            return new InMemoryEventStore($this->storage);
        }

        return new PostgresEventStoreHStore(new DoctrineConnection($this->connection), $this->tablePrefix);
    }

    public function personalData(): PersonalDataStorage
    {
        return $this->shouldUsePostgres()
            ? new PostgresPersonalDataStorage($this->connection, $this->tablePrefix)
            : new InMemoryPersonalDataStorage($this->storage);
    }

    private function shouldUsePostgres(): bool
    {
        if (null === $this->connection) {
            return false;
        }

        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }
}
