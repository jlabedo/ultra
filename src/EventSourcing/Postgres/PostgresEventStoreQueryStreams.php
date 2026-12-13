<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\ParameterType;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;

/**
 * PostgreSQL event store implementation backed by a normalized domain-identifier index.
 *
 * Events are stored once in the `events` table, while `event_domain_ids` stores one row per event domain
 * identifier. `load()` is lock-free. `append()` acquires transaction-scoped advisory locks, validates each
 * append condition checkpoint, and only then inserts new events.
 */
final class PostgresEventStoreQueryStreams extends PostgresEventStore
{
    protected const string IDENTIFIER_SEQUENCE = 'd.sequence';

    protected function identifierSource(): string
    {
        // Keep the ordered identifier scan driving the page. A merge join can
        // otherwise walk the journal from each cursor to the next matching row.
        return sprintf(
            '
            %s d CROSS JOIN LATERAL (SELECT * FROM %s WHERE sequence = d.sequence LIMIT 1) e
            WHERE d.identifier_name = ? AND d.identifier_value = r.identifier',
            $this->eventDomainIdsTable(),
            $this->eventsTable(),
        );
    }

    /**
     * @param list<Event> $events
     */
    protected function insertEvents(array $events): void
    {
        $placeholders = implode(', ', array_fill(
            0,
            count($events),
            '(?, ?::timestamptz, ?::jsonb, ?::uuid, ?::uuid, ?::uuid, ?::jsonb, ?::jsonb)',
        ));
        $params = [];
        foreach ($events as $event) {
            $params[] = $event->eventType;
            $params[] = $event->occurredAt->format('Y-m-d H:i:s.uP');
            $params[] = json_encode($event->payload, JSON_THROW_ON_ERROR);
            array_push($params, ...EventMetadataColumns::encode($event->metadata));
            // PHP can turn numeric dimension names into array indexes. The SQL expands a JSON object.
            $params[] = json_encode((object) $event->domainIds, JSON_THROW_ON_ERROR);
        }

        $this->connection->executeStatement(sprintf(<<<'SQL'
            WITH inserted_events AS (
                INSERT INTO %s (event_type, occurred_at, payload, message_id, correlation_id, causation_id, metadata, domain_ids)
                VALUES %s
                RETURNING sequence, domain_ids
            )
            INSERT INTO %s (sequence, identifier_name, identifier_value)
            SELECT e.sequence, id.key, id.value
            FROM inserted_events e
            CROSS JOIN LATERAL jsonb_each_text(e.domain_ids) AS id
            SQL, $this->eventsTable(), $placeholders, $this->eventDomainIdsTable()), $params);
    }

    private function eventDomainIdsTable(): string
    {
        return $this->tablePrefix . 'event_domain_ids';
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    protected function queryPredicate(StreamQuery $query): array
    {
        if (count($query->branches) > 1) {
            $partitions = $this->partitionPredicate($query);
            if (null !== $partitions) {
                return $partitions;
            }
        }
        $clauses = [];
        $params = [];
        $types = [];

        foreach ($query->branches as $branch) {
            $identifierClauses = [];
            $branchParams = [];
            $branchTypes = [];

            if (null !== $branch->requiredDimension) {
                $branchParams[] = $branch->requiredDimension;
                $branchTypes[] = ParameterType::STRING;
                $identifierClauses[] = sprintf('EXISTS (
                        SELECT 1
                        FROM %s d
                        WHERE d.sequence = e.sequence
                          AND d.identifier_name = ?
                    )', $this->eventDomainIdsTable());
            }

            // Exact domain identifier predicates
            $domainIdentifiers = $branch->domainIdentifiers;
            ksort($domainIdentifiers);
            foreach ($domainIdentifiers as $name => $value) {
                $identifierClauses[] = sprintf('EXISTS (
                        SELECT 1
                        FROM %s d
                        WHERE d.sequence = e.sequence
                          AND d.identifier_name = ?
                          AND d.identifier_value = ?
                    )', $this->eventDomainIdsTable());
                $branchParams[] = $name;
                $branchTypes[] = ParameterType::STRING;
                $branchParams[] = $value;
                $branchTypes[] = ParameterType::STRING;
            }

            $identifierPredicate = [] === $identifierClauses ? 'TRUE' : implode(' AND ', $identifierClauses);

            if ([] === $branch->eventTypes) {
                $clauses[] = sprintf('(%s)', $identifierPredicate);
                array_push($params, ...$branchParams);
                array_push($types, ...$branchTypes);

                continue;
            }

            $eventTypePlaceholders = implode(', ', array_fill(0, count($branch->eventTypes), '?'));
            $clauses[] = sprintf('(e.event_type IN (%s) AND %s)', $eventTypePlaceholders, $identifierPredicate);
            array_push($params, ...$branch->eventTypes, ...$branchParams);
            array_push($types, ...array_fill(0, count($branch->eventTypes), ParameterType::STRING), ...$branchTypes);
        }

        return [implode(' OR ', $clauses), $params, $types];
    }

    /** Collapse homogeneous alternatives into one semi-join against the identifier index.
     * @return null|array{string, list<string>, list<ParameterType>}
     */
    private function partitionPredicate(StreamQuery $query): ?array
    {
        $first = $query->branches[0];
        $name = array_key_first($first->domainIdentifiers);
        if (null === $name) {
            return null;
        }
        $values = [];
        foreach ($query->branches as $branch) {
            if (
                null !== $branch->requiredDimension
                || $first->eventTypes !== $branch->eventTypes
                || 1 !== count($branch->domainIdentifiers)
                || !isset($branch->domainIdentifiers[$name])
            ) {
                return null;
            }
            $values[] = $branch->domainIdentifiers[$name];
        }
        $types = $first->eventTypes;
        $filter = [] === $types
            ? ''
            : 'e.event_type IN (' . implode(', ', array_fill(0, count($types), '?')) . ') AND ';
        $sql = sprintf(
            '%sEXISTS (
            SELECT 1 FROM %s d WHERE d.sequence = e.sequence
              AND d.identifier_name = ? AND d.identifier_value IN (%s)
        )',
            $filter,
            $this->eventDomainIdsTable(),
            implode(', ', array_fill(0, count($values), '?')),
        );
        $params = [...$types, $name, ...$values];
        return [$sql, $params, array_fill(0, count($params), ParameterType::STRING)];
    }
}
