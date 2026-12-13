<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\Sequence;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\SharedExclusiveLockStrategy;

/**
 * PostgreSQL event store implementation backed by a normalized domain-identifier index.
 *
 * Events are stored once in the `events` table, while `event_domain_ids` stores one row per event domain
 * identifier. `load()` is lock-free. `append()` acquires transaction-scoped advisory locks, validates each
 * append condition checkpoint, and only then inserts new events.
 */
final class PostgresEventStoreQueryStreams implements EventStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly LockStrategy $lockStrategy = new SharedExclusiveLockStrategy(),
    ) {}

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query, sequences: []);
        }

        return null === $to
            ? $this->fetchCapturedEvents($query, $from, $batchSize)
            : $this->fetchBoundedEvents($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        if ([] === $events) {
            return;
        }
        $readQueries = array_map(
            static fn(AppendCondition $appendCondition): StreamQuery => $appendCondition->query,
            array_values($appendConditions),
        );

        $ownsTransaction = !$this->connection->isTransactionActive();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }

        try {
            $this->lockStrategy->acquire($this->connection, $this->tablePrefix, $readQueries, $events);

            AppendConditionCheck::assertSatisfied(
                $this->connection,
                $this->eventsTable(),
                $appendConditions,
                $this->fromPredicate(...),
                $this->queryPredicate(...),
            );

            $this->insertEvents($events);

            if ($ownsTransaction) {
                $this->connection->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Event>
     */
    private function mapEvents(array $rows): array
    {
        $events = [];
        foreach ($rows as $row) {
            /** @var array<array-key, mixed> $payload */
            $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, string> $domainIds */
            $domainIds = json_decode((string) $row['domain_ids'], true, 512, JSON_THROW_ON_ERROR);
            $events[] = new Event(
                eventType: (string) $row['event_type'],
                payload: $payload,
                domainIds: $domainIds,
                occurredAt: new \DateTimeImmutable((string) $row['occurred_at']),
                metadata: EventMetadataColumns::decode($row),
            );
        }

        return $events;
    }

    private function fetchCapturedEvents(StreamQuery $query, ?Checkpoint $from, int $batchSize): LoadResult
    {
        [$domainPredicate, $domainParams, $domainTypes] = $this->queryPredicate($query);
        [$fromPredicate, $fromParams, $fromTypes] = $this->fromPredicate($from);
        $params = [...$fromParams, ...$domainParams];
        $types = [...$fromTypes, ...$domainTypes];

        $whereClause = $this->andPredicates($fromPredicate, $domainPredicate);
        $params[] = $batchSize + 1;
        $types[] = ParameterType::INTEGER;

        $rows = $this->connection
            ->executeQuery(sprintf('WITH snap AS (SELECT pg_current_snapshot() AS s)
                 SELECT e.sequence,
                        CASE WHEN e.xid >= pg_snapshot_xmin(snap.s) THEN 1 ELSE 0 END AS in_gap,
                        e.event_type,
                        e.payload,
                        e.metadata, e.message_id, e.correlation_id, e.causation_id,
                        e.domain_ids,
                        e.occurred_at
                 FROM %s e, snap
                 WHERE %s
                 ORDER BY e.sequence ASC
                 LIMIT ?', $this->eventsTable(), $whereClause), $params, $types)
            ->fetchAllAssociative();

        $hasMore = count($rows) > $batchSize;
        if ($hasMore) {
            array_pop($rows);
        }

        return $this->loadResult($rows, $this->captureCheckpoint($from, $rows), $query, $hasMore);
    }

    private function fetchBoundedEvents(
        StreamQuery $query,
        ?Checkpoint $from,
        Checkpoint $to,
        int $batchSize,
    ): LoadResult {
        [$domainPredicate, $domainParams, $domainTypes] = $this->queryPredicate($query);
        [$fromPredicate, $fromParams, $fromTypes] = $this->fromPredicate($from);
        [$toPredicate, $toParams, $toTypes] = $this->toPredicate($to);
        $params = [...$fromParams, ...$toParams, ...$domainParams];
        $types = [...$fromTypes, ...$toTypes, ...$domainTypes];

        $whereClause = $this->andPredicates($fromPredicate, $toPredicate, $domainPredicate);
        $params[] = $batchSize + 1;
        $types[] = ParameterType::INTEGER;

        $rows = $this->connection
            ->executeQuery(sprintf('SELECT e.sequence, e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id, e.domain_ids, e.occurred_at
                 FROM %s e
                 WHERE %s
                 ORDER BY e.sequence ASC
                 LIMIT ?', $this->eventsTable(), $whereClause), $params, $types)
            ->fetchAllAssociative();

        if (count($rows) <= $batchSize) {
            return $this->loadResult($rows, $to, $query);
        }

        $rows = array_slice($rows, 0, $batchSize);

        return $this->loadResult(
            $rows,
            $this->captureCheckpoint($from, $rows, capturedInGap: false),
            $query,
            hasMore: true,
        );
    }

    /** @param list<array<string, mixed>> $rows */
    private function loadResult(
        array $rows,
        Checkpoint $checkpoint,
        StreamQuery $query,
        bool $hasMore = false,
    ): LoadResult {
        return new LoadResult(
            $this->mapEvents($rows),
            $checkpoint,
            $query,
            $hasMore,
            array_map(static fn(array $row): int => (int) $row['sequence'], $rows),
        );
    }

    /**
     * @param list<Event> $events
     */
    private function insertEvents(array $events): void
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

    private function eventsTable(): string
    {
        return $this->tablePrefix . 'events';
    }

    private function eventDomainIdsTable(): string
    {
        return $this->tablePrefix . 'event_domain_ids';
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    private function queryPredicate(StreamQuery $query): array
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

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    private function fromPredicate(?Checkpoint $from): array
    {
        if (null === $from) {
            return ['TRUE', [], []];
        }

        $predicate = ['e.sequence > ?'];
        $params = [$from->gapFloor->value];
        $types = [ParameterType::INTEGER];
        $gapSeqNos = $from->gapSeqNoValues();

        if ([] !== $gapSeqNos) {
            $predicate[] = 'e.sequence <> ALL(?)';
            $params[] = $this->sequenceArrayLiteral($gapSeqNos);
            $types[] = ParameterType::STRING;
        }

        return [implode(' AND ', $predicate), $params, $types];
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    private function toPredicate(Checkpoint $to): array
    {
        $params = [$to->gapFloor->value];
        $types = [ParameterType::INTEGER];

        if ($to->isSimplePosition()) {
            return ['e.sequence <= ?', $params, $types];
        }

        $params[] = $this->sequenceArrayLiteral($to->gapSeqNoValues());
        $types[] = ParameterType::STRING;

        return ['(e.sequence <= ? OR e.sequence = ANY(?))', $params, $types];
    }

    /**
     * @param list<int> $sequences
     */
    private function sequenceArrayLiteral(array $sequences): string
    {
        return sprintf('{%s}', implode(',', $sequences));
    }

    private function andPredicates(string ...$predicates): string
    {
        return implode(' AND ', array_map(static fn(string $predicate): string => sprintf(
            '(%s)',
            $predicate,
        ), $predicates));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function captureCheckpoint(?Checkpoint $from, array $rows, ?bool $capturedInGap = null): Checkpoint
    {
        $checkpoint = $from ?? Checkpoint::beginning();

        foreach ($rows as $row) {
            $checkpoint = $checkpoint->record(
                new Sequence((int) $row['sequence']),
                $capturedInGap ?? 1 === (int) $row['in_gap'],
            );
        }

        return $checkpoint;
    }
}
