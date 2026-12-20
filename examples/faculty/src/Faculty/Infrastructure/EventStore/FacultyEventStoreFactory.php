<?php

declare(strict_types=1);

namespace App\Faculty\Infrastructure\EventStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\InMemory\InMemoryStorage;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalDataStorage;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;

final readonly class FacultyEventStoreFactory
{
    private ?DoctrineConnection $sql;

    public const DEFAULT_TABLE_PREFIX = 'faculty_';

    public function __construct(
        private InMemoryStorage $storage,
        ?Connection $connection = null,
        private string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
    ) {
        $this->sql = $connection?->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? new DoctrineConnection($connection)
            : null;
    }

    public function create(): EventStore
    {
        if (null === $this->sql) {
            return new InMemoryEventStore($this->storage);
        }

        return new PostgresEventStoreHStore($this->sql, $this->tablePrefix);
    }

    public function personalData(): PersonalDataStorage
    {
        return null !== $this->sql
            ? new PostgresPersonalDataStorage($this->sql, $this->tablePrefix)
            : new InMemoryPersonalDataStorage($this->storage);
    }
}
