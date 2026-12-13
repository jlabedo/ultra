<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\ParameterType;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;

/**
 * PostgreSQL implementation of the event store backed by stream queries.
 *
 * Events are stored once in the `events` table, with `domain_ids` persisted directly as `hstore`. Queries are
 * resolved against optional event type filters and indexed `domain_ids` containment. `load()` is lock-free.
 * `append()` acquires transaction-scoped advisory locks, validates each append condition checkpoint, and only
 * then inserts new events.
 */
final class PostgresEventStoreHStore extends PostgresEventStore
{
    protected const string DOMAIN_COLUMNS = 'hstore_to_json(e.domain_ids) AS domain_ids';

    protected function identifierSource(): string
    {
        return $this->eventsTable() . ' e WHERE e.domain_ids @> hstore(CAST(? AS text), r.identifier)';
    }

    /**
     * @param list<Event> $events
     */
    protected function insertEvents(array $events): void
    {
        if ([] === $events) {
            return;
        }

        $placeholders = [];
        $params = [];
        foreach ($events as $event) {
            [$domainIdsSql, $domainIdsParams] = $this->hstoreValueExpression($event->domainIds);
            $placeholders[] = sprintf(
                '(?, ?::timestamptz, ?::jsonb, ?::uuid, ?::uuid, ?::uuid, ?::jsonb, %s)',
                $domainIdsSql,
            );
            $params[] = $event->eventType;
            $params[] = $event->occurredAt->format('Y-m-d H:i:s.uP');
            $params[] = json_encode($event->payload, JSON_THROW_ON_ERROR);
            array_push($params, ...EventMetadataColumns::encode($event->metadata));
            array_push($params, ...$domainIdsParams);
        }

        $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %1$s (event_type, occurred_at, payload, message_id, correlation_id, causation_id, metadata, domain_ids) VALUES %2$s',
                $this->eventsTable(),
                implode(', ', $placeholders),
            ),
            $params,
        );
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    protected function queryPredicate(StreamQuery $query): array
    {
        $clauses = [];
        $params = [];
        $types = [];

        foreach ($query->branches as $branch) {
            [$domainIdsSql, $domainIdsParams] = $this->hstoreValueExpression($branch->domainIdentifiers);
            $identifierPredicate = sprintf('e.domain_ids @> %s', $domainIdsSql);
            $identifierTypes = array_fill(0, count($domainIdsParams), ParameterType::STRING);

            if (null !== $branch->requiredDimension) {
                $domainIdsParams[] = $branch->requiredDimension;
                $identifierTypes[] = ParameterType::STRING;
                $identifierPredicate .= ' AND (e.domain_ids -> ?) IS NOT NULL';
            }

            if ([] === $branch->eventTypes) {
                $clauses[] = sprintf('(%s)', $identifierPredicate);
                array_push($params, ...$domainIdsParams);
                array_push($types, ...$identifierTypes);

                continue;
            }

            $eventTypePlaceholders = implode(', ', array_fill(0, count($branch->eventTypes), '?'));
            $clauses[] = sprintf('(e.event_type IN (%s) AND %s)', $eventTypePlaceholders, $identifierPredicate);

            array_push($params, ...$branch->eventTypes, ...$domainIdsParams);
            array_push(
                $types,
                ...array_fill(0, count($branch->eventTypes), ParameterType::STRING),
                ...$identifierTypes,
            );
        }

        return [implode(' OR ', $clauses), $params, $types];
    }

    /**
     * @param array<string, string> $values
     *
     * @return array{0: string, 1: list<string>}
     */
    private function hstoreValueExpression(array $values): array
    {
        if ([] === $values) {
            return ["''::hstore", []];
        }

        ksort($values);

        $params = [];
        foreach ($values as $key => $value) {
            $params[] = $key;
            $params[] = $value;
        }

        return [
            sprintf('hstore(ARRAY[%s]::text[])', implode(', ', array_fill(0, count($params), '?'))),
            $params,
        ];
    }
}
