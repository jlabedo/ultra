<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres\LockStrategy;

use Ultra\Dbal\Connection;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;

interface LockStrategy
{
    public function name(): string;

    /**
     * @return list<string>
     */
    public function createStatements(string $tablePrefix): array;

    /**
     * @return list<string>
     */
    public function dropStatements(string $tablePrefix): array;

    /**
     * Submit transaction-scoped locks in order. The first check follows as a separate statement.
     * Await any lock result needed to determine which commands to submit next.
     *
     * @param list<StreamQuery> $readQueries
     * @param list<Event>       $writeEvents
     */
    public function acquire(Connection $connection, string $tablePrefix, array $readQueries, array $writeEvents): void;
}
