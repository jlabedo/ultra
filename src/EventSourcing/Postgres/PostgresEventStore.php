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
use Ultra\EventStore\StreamRead;
use Ultra\EventStore_Postgres\LockStrategy\InlineLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\SharedExclusiveLockStrategy;

/** @internal Shared journal reads, checkpointing and transactional appends. */
abstract class PostgresEventStore implements EventStore
{
    protected const string IDENTIFIER_SEQUENCE = 'e.sequence';
    protected const string DOMAIN_COLUMNS = 'e.domain_ids';

    /**
     * @param array<string, string> $values
     * @return array{string, list<string>}
     */
    abstract protected function domainIdsExpression(array $values): array;

    protected function insertSql(string $insert): string
    {
        return $insert;
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    abstract protected function queryPredicate(StreamQuery $query): array;

    /** SQL selecting journal rows for one exact identifier from the current input row. */
    abstract protected function identifierSource(): string;

    public function __construct(
        protected readonly Connection $connection,
        protected readonly string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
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

    public function loadMany(array $reads, ?int $batchSize = null): array
    {
        $limit = StreamRead::pageSize(count($reads), $batchSize);
        if (1 === count($reads)) {
            $key = array_key_first($reads);
            return [$key => $this->load($reads[$key]->query, $reads[$key]->from, batchSize: $limit)];
        }
        if ([] === $reads) {
            return [];
        }
        $ordered = array_values($reads);
        $rows = $this->identifierPages($ordered, $limit) ?? $this->mixedPages($ordered, $limit);
        $pages = [];
        $slot = 0;
        foreach ($reads as $key => $read) {
            $pages[$key] = $this->capturedPage($rows[$slot++] ?? [], $read->query, $read->from, $limit);
        }
        return $pages;
    }

    /**
     * A common query shape needs only one plan, regardless of the number of cursors.
     * @param non-empty-list<StreamRead> $reads
     * @return array<int, list<array<string, mixed>>>|null
     */
    private function identifierPages(array $reads, int $limit): ?array
    {
        $first = $reads[0]->query->branches[0] ?? null;
        if (null === $first || [] === $first->domainIdentifiers) {
            return null;
        }
        $name = array_key_first($first->domainIdentifiers);
        $inputs = [];
        foreach ($reads as $slot => $read) {
            $branch = $read->query->branches[0] ?? null;
            if (
                null === $branch
                || 1 !== count($read->query->branches)
                || null !== $branch->requiredDimension
                || 1 !== count($branch->domainIdentifiers)
                || !isset($branch->domainIdentifiers[$name])
                || $first->eventTypes !== $branch->eventTypes
            ) {
                return null;
            }
            $inputs[] = [
                'slot' => $slot,
                'identifier' => $branch->domainIdentifiers[$name],
                'after_seq' => $read->from?->gapFloor->value ?? 0,
                'gaps' => $read->from?->gapSeqNoValues() ?? [],
            ];
        }
        $filter = [] === $first->eventTypes
            ? ''
            : ' AND e.event_type IN (' . implode(', ', array_fill(0, count($first->eventTypes), '?')) . ')';
        $sql = sprintf(<<<'SQL'
            WITH snap AS (SELECT pg_current_snapshot() AS s)
            SELECT r.slot, page.*
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS r(slot int, identifier text, after_seq bigint, gaps bigint[])
            CROSS JOIN snap
            CROSS JOIN LATERAL (
                SELECT e.sequence, CASE WHEN e.xid >= pg_snapshot_xmin(snap.s) THEN 1 ELSE 0 END AS in_gap,
                       e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id,
                       %s, e.occurred_at
                FROM %s
                  AND %3$s > r.after_seq AND %3$s <> ALL(r.gaps) %4$s
                ORDER BY %3$s LIMIT ?
            ) page
            ORDER BY r.slot, page.sequence
            SQL, static::DOMAIN_COLUMNS, $this->identifierSource(), static::IDENTIFIER_SEQUENCE, $filter);
        $params = [json_encode($inputs, JSON_THROW_ON_ERROR), $name, ...$first->eventTypes, $limit + 1];
        $rows = [];
        foreach ($this->connection->executeQuery($sql, $params)->iterateAssociative() as $row) {
            $rows[(int) $row['slot']][] = $row;
        }
        return $rows;
    }

    /** @param list<StreamRead> $reads
     * @return array<int, list<array<string, mixed>>>
     */
    private function mixedPages(array $reads, int $limit): array
    {
        $queries = [];
        $params = [];
        $types = [];
        $rows = [];
        foreach ($reads as $slot => $read) {
            if ($read->query->isEmpty()) {
                continue;
            }
            [$sql, $values, $bindings] = $this->captureQuery($read->query, $read->from, $limit, $slot);
            if ([] !== $queries && (count($queries) >= 256 || (count($params) + count($values)) > 65_535)) {
                $this->readPages($queries, $params, $types, $rows);
                $queries = [];
                $params = [];
                $types = [];
            }
            $queries[] = '(' . $sql . ')';
            array_push($params, ...$values);
            array_push($types, ...$bindings);
        }
        if ([] !== $queries) {
            $this->readPages($queries, $params, $types, $rows);
        }
        return $rows;
    }

    /**
     * @param list<string> $queries
     * @param list<int|string> $params
     * @param list<ParameterType> $types
     * @param array<int, list<array<string, mixed>>> $rows
     */
    private function readPages(array $queries, array $params, array $types, array &$rows): void
    {
        $sql =
            'WITH snap AS (SELECT pg_current_snapshot() AS s) '
            . implode(' UNION ALL ', $queries)
            . ' ORDER BY slot, sequence';
        foreach ($this->connection->executeQuery($sql, $params, $types)->iterateAssociative() as $row) {
            $rows[(int) $row['slot']][] = $row;
        }
    }

    private function fetchCapturedEvents(StreamQuery $query, ?Checkpoint $from, int $batchSize): LoadResult
    {
        [$sql, $params, $types] = $this->captureQuery($query, $from, $batchSize);
        $rows = $this->connection
            ->executeQuery('WITH snap AS (SELECT pg_current_snapshot() AS s) ' . $sql, $params, $types)
            ->fetchAllAssociative();
        return $this->capturedPage($rows, $query, $from, $batchSize);
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    private function captureQuery(StreamQuery $query, ?Checkpoint $from, int $batchSize, ?int $slot = null): array
    {
        [$domain, $values, $bindings] = $this->queryPredicate($query);
        [$position, $params, $types] = $this->fromPredicate($from);
        return [
            sprintf(
                'SELECT %se.sequence,
                        CASE WHEN e.xid >= pg_snapshot_xmin(snap.s) THEN 1 ELSE 0 END AS in_gap,
                        e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id,
                        %s, e.occurred_at
                 FROM %s e, snap
                 WHERE (%s) AND (%s)
                 ORDER BY e.sequence ASC LIMIT ?',
                null === $slot ? '' : $slot . ' AS slot, ',
                static::DOMAIN_COLUMNS,
                $this->eventsTable(),
                $position,
                $domain,
            ),
            [...$params, ...$values, $batchSize + 1],
            [...$types, ...$bindings, ParameterType::INTEGER],
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function capturedPage(array $rows, StreamQuery $query, ?Checkpoint $from, int $batchSize): LoadResult
    {
        $hasMore = count($rows) > $batchSize;
        if ($hasMore) {
            array_pop($rows);
        }
        return $this->loadResult($rows, $this->captureCheckpoint($from, $rows), $query, $hasMore);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        if ([] === $events) {
            return;
        }
        // A guarded append needs a fresh snapshot after any lock wait.
        if ([] === $appendConditions && $this->lockStrategy instanceof InlineLockStrategy) {
            $this->insertEvents($events, $this->lockStrategy->lockCall($this->tablePrefix, [], $events));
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
     * @param list<Event> $events
     * @param array{string, list<string>}|null $lock
     */
    private function insertEvents(array $events, ?array $lock = null): void
    {
        $columns = 'event_type, occurred_at, payload, message_id, correlation_id, causation_id, metadata, domain_ids';
        $rows = [];
        $params = [];
        foreach ($events as $event) {
            [$ids, $values] = $this->domainIdsExpression($event->domainIds);
            $rows[] = '?::text, ?::timestamptz, ?::jsonb, ?::uuid, ?::uuid, ?::uuid, ?::jsonb, ' . $ids;
            $params[] = $event->eventType;
            $params[] = $event->occurredAt->format('Y-m-d H:i:s.uP');
            $params[] = json_encode($event->payload, JSON_THROW_ON_ERROR);
            array_push($params, ...EventMetadataColumns::encode($event->metadata), ...$values);
        }

        if (null === $lock) {
            $source = 'VALUES (' . implode('), (', $rows) . ')';
        } else {
            // The one-row function must run before INSERT assigns journal sequences.
            [$call, $arguments] = $lock;
            array_push($params, ...$arguments);
            if (1 === count($rows)) {
                $source = "SELECT {$rows[0]} FROM {$call}";
            } else {
                // Keep the caller's order even if PostgreSQL reorders the join.
                foreach ($rows as $ordinal => $row) {
                    $rows[$ordinal] = "({$ordinal}, {$row})";
                }
                $values = implode(', ', $rows);
                $source = <<<SQL
                    SELECT {$columns}
                    FROM (VALUES {$values}) AS batch(ordinal, {$columns})
                    CROSS JOIN {$call} AS locks
                    ORDER BY ordinal
                    SQL;
            }
        }
        $sql = $this->insertSql("INSERT INTO {$this->eventsTable()} ({$columns}) {$source}");
        $this->connection->executeStatement($sql, $params);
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
            ->executeQuery(
                sprintf('SELECT e.sequence, e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id, %s, e.occurred_at
                 FROM %s e
                 WHERE %s
                 ORDER BY e.sequence ASC
                 LIMIT ?', static::DOMAIN_COLUMNS, $this->eventsTable(), $whereClause),
                $params,
                $types,
            )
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

    protected function eventsTable(): string
    {
        return $this->tablePrefix . 'events';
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
