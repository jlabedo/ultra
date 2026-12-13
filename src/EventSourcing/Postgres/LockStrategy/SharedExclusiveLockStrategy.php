<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres\LockStrategy;

use Doctrine\DBAL\Connection;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;
use Ultra\Schema\PostgresFunctionDefinition;
use Ultra\Schema\PostgresSqlGenerator;

/**
 * Former lock strategy: read keys use shared advisory locks, write keys use exclusive advisory locks.
 */
final readonly class SharedExclusiveLockStrategy implements SchemaLockStrategy, InlineLockStrategy
{
    public function name(): string
    {
        return 'shared-exclusive';
    }

    public function functionDefinitions(string $tablePrefix): array
    {
        return [new PostgresFunctionDefinition(
            id: 'event_store.lock.shared_exclusive',
            name: strtolower($tablePrefix . 'acquire_advisory_locks'),
            arguments: ['lock_ids' => 'bigint[]', 'exclusive_modes' => 'boolean[]'],
            returnType: 'void',
            language: 'plpgsql',
            body: <<<'SQL'
                DECLARE
                    position INTEGER;
                BEGIN
                    IF COALESCE(array_length(lock_ids, 1), 0) <> COALESCE(array_length(exclusive_modes, 1), 0) THEN
                        RAISE EXCEPTION 'Lock id and mode array lengths must match';
                    END IF;

                    FOR position IN 1..COALESCE(array_length(lock_ids, 1), 0)
                    LOOP
                        IF exclusive_modes[position] THEN
                            PERFORM pg_advisory_xact_lock(lock_ids[position]);
                        ELSE
                            PERFORM pg_advisory_xact_lock_shared(lock_ids[position]);
                        END IF;
                    END LOOP;
                END;
                SQL,
        )];
    }

    public function createStatements(string $tablePrefix): array
    {
        return array_map(
            new PostgresSqlGenerator()->createFunctionStatement(...),
            $this->functionDefinitions($tablePrefix),
        );
    }

    public function dropStatements(string $tablePrefix): array
    {
        return [
            sprintf('DROP FUNCTION IF EXISTS %sacquire_advisory_locks(BIGINT[], BOOLEAN[])', $tablePrefix),
        ];
    }

    public function acquire(Connection $connection, string $tablePrefix, array $readQueries, array $writeEvents): void
    {
        $call = $this->lockCall($tablePrefix, $readQueries, $writeEvents);
        if (null !== $call) {
            $connection->executeQuery('SELECT ' . $call[0], $call[1])->free();
        }
    }

    public function lockCall(string $tablePrefix, array $readQueries, array $writeEvents): ?array
    {
        [$readKeys, $writeKeys] = $this->lockKeys($readQueries, $writeEvents);
        $modeByKey = [];
        foreach ($readKeys as $readKey) {
            $modeByKey[$readKey] = 'shared';
        }
        foreach ($writeKeys as $writeKey) {
            $modeByKey[$writeKey] = 'exclusive';
        }

        if ([] === $modeByKey) {
            return null;
        }

        $lockInstructions = [];
        foreach ($modeByKey as $queryStreamKey => $mode) {
            $lockId = $this->advisoryLockId($queryStreamKey);
            if (isset($lockInstructions[$lockId]) && 'exclusive' === $lockInstructions[$lockId]) {
                continue;
            }

            $lockInstructions[$lockId] = $mode;
        }

        ksort($lockInstructions, SORT_NUMERIC);

        return [
            sprintf('%s(?::bigint[], ?::boolean[])', $this->acquireAdvisoryLocksFunction($tablePrefix)),
            [
                $this->postgresIntArrayLiteral(array_keys($lockInstructions)),
                $this->postgresBoolArrayLiteral(array_values($lockInstructions)),
            ],
        ];
    }

    /**
     * @param list<StreamQuery> $readQueries
     * @param list<Event>       $writeEvents
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function lockKeys(array $readQueries, array $writeEvents): array
    {
        $lockKeys = new StreamQueryLockKeys();
        $readKeys = [];
        foreach ($readQueries as $query) {
            foreach ($lockKeys->readKeys($query) as $readKey) {
                $readKeys[$readKey] = true;
            }
        }

        $writeKeys = [];
        foreach ($writeEvents as $event) {
            foreach ($lockKeys->writeKeysForEvent($event->eventType, $event->domainIds) as $writeKey) {
                $writeKeys[$writeKey] = true;
            }
        }

        return [array_keys($readKeys), array_keys($writeKeys)];
    }

    private function acquireAdvisoryLocksFunction(string $tablePrefix): string
    {
        return $tablePrefix . 'acquire_advisory_locks';
    }

    private function advisoryLockId(string $queryStreamKey): int
    {
        return unpack('J', hash('xxh3', $queryStreamKey, true))[1];
    }

    /**
     * @param list<int> $values
     */
    private function postgresIntArrayLiteral(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    /**
     * @param list<string> $values
     */
    private function postgresBoolArrayLiteral(array $values): string
    {
        $encoded = array_map(static fn(string $value): string => 'exclusive' === $value ? 'true' : 'false', $values);

        return '{' . implode(',', $encoded) . '}';
    }
}
