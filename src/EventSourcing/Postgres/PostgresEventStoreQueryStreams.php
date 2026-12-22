<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\ParameterType;
use Ultra\EventStore\StreamQuery;
use Ultra\Schema\Codec\ArrayCodec;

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

    protected function identifierFilters(IdentifierPartition $partition): array
    {
        $params = $partition->eventTypes;
        $late = [] === $params
            ? ''
            : ' AND e.event_type IN (' . implode(', ', array_fill(0, count($params), '?')) . ')';
        $tail = $late;
        foreach ($partition->common as $key => $value) {
            // Match the index sequence before looking up the journal row for each tail candidate.
            $late .= ' AND ' . $this->identifierPredicate('e.sequence');
            $tail .= ' AND ' . $this->identifierPredicate('d.sequence');
            $params[] = (string) $key;
            $params[] = $value;
        }

        return [$late, $tail, $params];
    }

    private function identifierPredicate(string $sequence, bool $many = false): string
    {
        $comparison = $many ? '= ANY(?::text[])' : '= ?';

        return "EXISTS (SELECT 1 FROM {$this->eventDomainIdsTable()} s
                WHERE s.sequence = {$sequence} AND s.identifier_name = ? AND s.identifier_value {$comparison})";
    }

    protected function domainIdsExpression(array $values): array
    {
        // Numeric dimension names must still encode as object keys.
        return ['?::jsonb', [json_encode((object) $values, JSON_THROW_ON_ERROR)]];
    }

    protected function insertSql(string $insert): string
    {
        return sprintf(<<<'SQL'
            WITH inserted_events AS (
                %s
                RETURNING sequence, domain_ids
            )
            INSERT INTO %s (sequence, identifier_name, identifier_value)
            SELECT e.sequence, id.key, id.value
            FROM inserted_events e
            CROSS JOIN LATERAL jsonb_each_text(e.domain_ids) AS id
            SQL, $insert, $this->eventDomainIdsTable());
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

            foreach ($branch->domainIdentifiers as $name => $value) {
                $identifierClauses[] = $this->identifierPredicate('e.sequence');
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

    /**
     * Match common identifiers once and bind the varying values as one PostgreSQL array.
     * @return null|array{string, list<int|string>, list<ParameterType>}
     */
    private function partitionPredicate(StreamQuery $query): ?array
    {
        $partition = IdentifierPartition::detect($query->branches);
        if (null === $partition) {
            return null;
        }
        $values = [];
        foreach ($query->branches as $branch) {
            $values[] = $branch->domainIdentifiers[$partition->name];
        }

        $params = $partition->eventTypes;
        $filters = [];
        if ([] !== $params) {
            $filters[] = 'e.event_type IN (' . implode(', ', array_fill(0, count($params), '?')) . ')';
        }
        foreach ($partition->common as $name => $value) {
            $filters[] = $this->identifierPredicate('e.sequence');
            $params[] = $name;
            $params[] = $value;
        }
        $filters[] = $this->identifierPredicate('e.sequence', many: true);
        $params[] = $partition->name;
        $params[] = new ArrayCodec()->encode($values);

        return [implode(' AND ', $filters), $params, array_fill(0, count($params), ParameterType::STRING)];
    }
}
