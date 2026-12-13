<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres\LockStrategy;

use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;

/** @internal A single PostgreSQL function call that returns one row after acquiring all locks. */
interface InlineLockStrategy extends LockStrategy
{
    /**
     * @param list<StreamQuery> $readQueries
     * @param list<Event> $writeEvents
     * @return array{string, list<string>}|null SQL function call and its bound arguments, or no locks.
     */
    public function lockCall(string $tablePrefix, array $readQueries, array $writeEvents): ?array;
}
