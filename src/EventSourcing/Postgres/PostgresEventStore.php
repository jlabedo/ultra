<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamRead;
use Ultra\EventStore\TransactionSnapshot;
use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\InlineLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;
use Ultra\Postgres\Rows;
use Ultra\Postgres\Session;
use Ultra\Time\Instant;

/** @internal Shared journal reads, checkpointing and transactional appends. */
abstract class PostgresEventStore implements EventStore
{
    // Planning a separate query pays off only across large gaps in the journal.
    private const int IDENTIFIER_SPLIT_DISTANCE = 5_000;

    protected const string IDENTIFIER_VALUE = 'e.domain_ids ->> CAST(? AS text)';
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

    /** @return array{string, list<int|string>} */
    abstract protected function queryPredicate(StreamQuery $query): array;

    /** SQL selecting journal rows for one exact identifier from the current input row. */
    abstract protected function identifierSource(): string;

    /** @return array{string, string}|null Predicates for one shared identifier in the late scan and ordered tail. */
    protected function sharedIdentifierPredicates(): ?array
    {
        return null;
    }

    public function __construct(
        protected readonly Session $connection,
        protected readonly string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        private readonly LockStrategy $lockStrategy = new BucketLockStrategy(),
    ) {}

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return Futures::value(
                new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query, sequences: [], transactionIds: []),
            );
        }

        if (null !== $to) {
            return $this->fetchBoundedEvents($query, $from, $to, $batchSize);
        }
        [$sql, $params] = $this->captureQuery($query, $from, $batchSize);
        return $this->connection
            ->query($this->withSnapshot($sql, false), $params)
            ->then(fn(Rows $result): LoadResult => $this->capturedPage(
                $result->fetchAllAssociative(),
                $query,
                $from,
                $batchSize,
            ));
    }

    public function loadMany(array $reads, ?int $batchSize = null): Future
    {
        $limit = StreamRead::pageSize(count($reads), $batchSize);
        if (1 === count($reads)) {
            $key = array_key_first($reads);
            return $this->load(
                $reads[$key]->query,
                $reads[$key]->from,
                batchSize: $limit,
            )->then(static fn(LoadResult $page): array => [$key => $page]);
        }
        if ([] === $reads) {
            return Futures::value([]);
        }
        $ordered = array_values($reads);
        $results = $this->identifierPages($ordered, $limit) ?? $this->mixedPages($ordered, $limit);
        return $results->then(function (array $rows) use ($reads, $limit): array {
            $pages = [];
            $slot = 0;
            foreach ($reads as $key => $read) {
                $pages[$key] = $this->capturedPage($rows[$slot++] ?? [], $read->query, $read->from, $limit);
            }
            return $pages;
        });
    }

    /**
     * @param non-empty-list<StreamRead> $reads
     * @return Future<array<int, list<array<string, mixed>>>>|null
     */
    private function identifierPages(array $reads, int $limit): ?Future
    {
        $branches = [];
        $positions = [];
        foreach ($reads as $read) {
            if (1 !== count($read->query->branches)) {
                return null;
            }
            $branches[] = $read->query->branches[0];
            $snapshots = $read->from->snapshots ?? [];
            if (count($snapshots) > 1) {
                return null;
            }
            $positions[] = [] === $snapshots ? 0 : $snapshots[0]->through;
        }

        $partition = IdentifierPartition::detect($branches);
        if (null === $partition) {
            return null;
        }

        $filters = $this->identifierFilters($partition);
        if (null === $filters) {
            return null;
        }
        $name = $partition->name;
        $queries = [];
        $params = [];
        foreach ($this->identifierGroups($positions) as $slots) {
            if (1 === count($slots)) {
                $slot = $slots[0];
                $read = $reads[$slot];
                [$sql, $values] = $this->captureQuery($read->query, $read->from, $limit, $slot);
            } else {
                [$sql, $values] = $this->identifierQuery($reads, $slots, $name, $filters, $limit);
            }
            if ((count($params) + count($values)) > 65_535) {
                // Try one cursor group before falling back to separately bounded statements.
                [$sql, $params] = $this->identifierQuery($reads, array_keys($reads), $name, $filters, $limit);
                if (count($params) > 65_535) {
                    return null;
                }
                $queries = [$sql];
                break;
            }
            $queries[] = '(' . $sql . ')';
            array_push($params, ...$values);
        }
        return $this->readPages($queries, $params);
    }

    /** @return array{string, string, list<string>}|null */
    private function identifierFilters(IdentifierPartition $partition): ?array
    {
        $params = $partition->eventTypes;
        $late = [] === $params
            ? ''
            : ' AND e.event_type IN (' . implode(', ', array_fill(0, count($params), '?')) . ')';
        $tail = $late;
        if ([] !== $partition->common) {
            $predicates = $this->sharedIdentifierPredicates();
            if (null === $predicates) {
                return null;
            }
            [$latePredicate, $tailPredicate] = $predicates;
            foreach ($partition->common as $key => $value) {
                $late .= ' AND ' . $latePredicate;
                $tail .= ' AND ' . $tailPredicate;
                $params[] = (string) $key;
                $params[] = $value;
            }
        }

        return [$late, $tail, $params];
    }

    /**
     * Split at gaps between adjacent cursors. A distant reader otherwise widens
     * the shared late-commit scan from its xmax to the newest reader's sequence.
     * Keep nearby cursors together to amortize planning and index lookups.
     *
     * @param non-empty-list<int> $positions
     * @return non-empty-list<non-empty-list<int>>
     */
    private function identifierGroups(array $positions): array
    {
        if ((max($positions) - min($positions)) < self::IDENTIFIER_SPLIT_DISTANCE) {
            return [array_keys($positions)];
        }
        asort($positions);
        $groups = [];
        $slots = [];
        $previous = 0;
        foreach ($positions as $slot => $position) {
            if ([] !== $slots && ($position - $previous) >= self::IDENTIFIER_SPLIT_DISTANCE) {
                $groups[] = $slots;
                if (count($groups) >= 256) {
                    return [array_keys($positions)];
                }
                $slots = [];
            }
            $slots[] = $slot;
            $previous = $position;
        }
        $groups[] = $slots;
        return $groups;
    }

    /**
     * @param non-empty-list<StreamRead> $reads
     * @param non-empty-list<int> $slots
     * @param array{string, string, list<string>} $filters
     * @return array{string, list<int|string>}
     */
    private function identifierQuery(array $reads, array $slots, string $name, array $filters, int $limit): array
    {
        [$late, $tail, $filterParams] = $filters;
        $inputs = [];
        $minXmax = PHP_INT_MAX;
        $maxThrough = 0;
        $minAfter = PHP_INT_MAX;
        $active = [];
        foreach ($slots as $slot) {
            $read = $reads[$slot];
            $branch = $read->query->branches[0];
            $snapshot = $read->from->snapshots[0] ?? null;
            if (null !== $snapshot?->xmax) {
                $maxThrough = max($maxThrough, $snapshot->through);
                $minXmax = min($minXmax, $snapshot->xmax);
                foreach ($snapshot->inProgress as $xid) {
                    $active[$xid] = $xid;
                }
            }
            $minAfter = min($minAfter, $snapshot->through ?? 0);
            $inputs[] = [
                'through' => $snapshot->through ?? 0,
                'xmax' => $snapshot?->xmax,
                'active' => $snapshot->inProgress ?? [],
                'own' => $snapshot?->own,
                'slot' => $slot,
                'identifier' => $branch->domainIdentifiers[$name],
            ];
        }
        $source = $this->identifierSource();
        $sequence = static::IDENTIFIER_SEQUENCE;
        $domain = static::DOMAIN_COLUMNS;
        $table = $this->eventsTable();
        $identifier = static::IDENTIFIER_VALUE;
        // A constant bound lets the planner cost the xid index. Per-slot bounds alone
        // can produce a primary-key scan of the entire journal for each identifier.
        // OFFSET 0 keeps that index scan independent of the join. Materialize only
        // matches so a single stale cursor cannot make every slot rescan the backlog.
        $sql = <<<SQL
            WITH inputs AS MATERIALIZED (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS input(
                    slot int, identifier text, through bigint, xmax xid8, active xid8[], own xid8
                ) LIMIT ?
            ), late AS MATERIALIZED (
                SELECT r.slot, e.*
                FROM (
                    SELECT * FROM {$table} e
                    WHERE e.sequence <= ? AND (e.xid >= ?::xid8 OR e.xid = ANY(?::xid8[])) {$late}
                    OFFSET 0
                ) e
                JOIN inputs r ON {$identifier} = r.identifier
                WHERE r.xmax IS NOT NULL AND e.sequence <= r.through
                  AND (e.xid >= r.xmax OR e.xid = ANY(r.active)) AND e.xid IS DISTINCT FROM r.own
            )
            SELECT r.slot, page.*
            FROM inputs r
            CROSS JOIN LATERAL (
                (SELECT e.sequence, e.xid, e.event_type, e.payload, e.metadata, e.message_id,
                        e.correlation_id, e.causation_id, {$domain}, e.occurred_at
                 FROM {$source}
                   AND {$sequence} > ? AND {$sequence} > r.through {$tail}
                 ORDER BY {$sequence} LIMIT ?)
                UNION ALL
                (SELECT e.sequence, e.xid, e.event_type, e.payload, e.metadata, e.message_id,
                        e.correlation_id, e.causation_id, {$domain}, e.occurred_at
                 FROM late e WHERE e.slot = r.slot
                 ORDER BY e.sequence LIMIT ?)
                ORDER BY sequence LIMIT ?
            ) page
            SQL;
        $params = [
            json_encode($inputs, JSON_THROW_ON_ERROR),
            count($inputs),
            $maxThrough,
            (string) $minXmax,
            $this->transactionArrayLiteral(array_values($active)),
            ...$filterParams,
            $name,
            $name,
            $minAfter,
            ...$filterParams,
            $limit + 1,
            $limit + 1,
            $limit + 1,
        ];
        return [$sql, $params];
    }

    /** @param list<StreamRead> $reads
     * @return Future<array<int, list<array<string, mixed>>>>
     */
    private function mixedPages(array $reads, int $limit): Future
    {
        $queries = [];
        $params = [];
        $groups = [];
        foreach ($reads as $slot => $read) {
            if ($read->query->isEmpty()) {
                continue;
            }
            [$sql, $values] = $this->captureQuery($read->query, $read->from, $limit, $slot);
            if ([] !== $queries && (count($queries) >= 256 || (count($params) + count($values)) > 65_535)) {
                $groups[] = $this->readPages($queries, $params);
                $queries = [];
                $params = [];
            }
            $queries[] = '(' . $sql . ')';
            array_push($params, ...$values);
        }
        if ([] !== $queries) {
            $groups[] = $this->readPages($queries, $params);
        }
        if (1 === count($groups)) {
            return $groups[0];
        }
        return Futures::all($groups)->then(static fn(array $pages): array => array_replace([], ...$pages));
    }

    /**
     * @param list<string> $queries
     * @param list<int|string> $params
     * @return Future<array<int, list<array<string, mixed>>>>
     */
    private function readPages(array $queries, array $params): Future
    {
        $sql = $this->withSnapshot(implode(' UNION ALL ', $queries), true);
        return $this->connection
            ->query($sql, $params)
            ->then(static function (Rows $result): array {
                $rows = [];
                while (false !== ($row = $result->fetchAssociative())) {
                    $rows[(int) $row['slot']][] = $row;
                }
                return $rows;
            });
    }

    /** Send the active transaction list once per page, even under high write concurrency. */
    private function withSnapshot(string $sql, bool $many): string
    {
        $partition = $many ? 'PARTITION BY slot' : '';
        $order = $many ? 'slot, sequence' : 'sequence';
        return <<<SQL
            SELECT page.*, CASE WHEN row_number() OVER ({$partition} ORDER BY sequence) = 1
                   THEN pg_current_snapshot() END AS snapshot, pg_current_xact_id_if_assigned() AS own
            FROM ({$sql}) page ORDER BY {$order}
            SQL;
    }

    /** @return array{string, list<int|string>} */
    private function captureQuery(StreamQuery $query, ?Checkpoint $from, int $batchSize, ?int $slot = null): array
    {
        [$domain, $values] = $this->queryPredicate($query);
        $select = sprintf(
            'SELECT %se.sequence, e.xid,
                    e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id,
                    %s, e.occurred_at
             FROM %s e',
            null === $slot ? '' : $slot . ' AS slot, ',
            static::DOMAIN_COLUMNS,
            $this->eventsTable(),
        );
        $end = 0;
        $transactional = false;
        foreach ($from->snapshots ?? [] as $snapshot) {
            $end = max($end, $snapshot->through);
            $transactional = $transactional || null !== $snapshot->xmax;
        }
        // Separate the ordered tail from late commits so LIMIT can seek straight into the sequence index.
        $sql = "{$select} WHERE e.sequence > ? AND ({$domain}) ORDER BY e.sequence LIMIT ?";
        $params = [$end, ...$values, $batchSize + 1];
        if (!$transactional) {
            return [$sql, $params];
        }
        // Ordering the late branch by an expression avoids a LIMIT-driven primary-key scan of old history.
        [$late, $lateParams] = $this->fromPredicate($from, $end);
        return [
            "({$sql}) UNION ALL ({$select} WHERE ({$late}) AND ({$domain}) ORDER BY e.sequence + 0 LIMIT ?) ORDER BY sequence LIMIT ?",
            [...$params, ...$lateParams, ...$values, $batchSize + 1, $batchSize + 1],
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function capturedPage(array $rows, StreamQuery $query, ?Checkpoint $from, int $batchSize): LoadResult
    {
        $hasMore = count($rows) > $batchSize;
        if ($hasMore) {
            array_pop($rows);
        }
        return $this->loadResult($rows, $this->captureCheckpoint($from, $rows, $hasMore), $query, $hasMore);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        if ([] === $events && [] === $appendConditions) {
            return;
        }
        // A guarded append needs a fresh snapshot after any lock wait.
        if ([] === $appendConditions && $this->lockStrategy instanceof InlineLockStrategy) {
            $this->insertEvents($events, $this->lockStrategy->lockCall($this->tablePrefix, [], $events));
            return;
        }

        $transactions = $this->connection->transactions();
        if ($transactions->isTransactionActive()) {
            $this->appendUnderLocks($events, $appendConditions);
        } else {
            $transactions->transactional(fn() => $this->appendUnderLocks($events, $appendConditions));
        }
    }

    /**
     * @param list<Event> $events
     * @param array<array-key, AppendCondition> $conditions
     */
    private function appendUnderLocks(array $events, array $conditions): void
    {
        $queries = array_map(
            static fn(AppendCondition $condition): StreamQuery => $condition->query,
            array_values($conditions),
        );
        $this->lockStrategy->acquire($this->connection, $this->tablePrefix, $queries, $events);
        AppendConditionCheck::assertSatisfied(
            $this->connection,
            $this->eventsTable(),
            $conditions,
            $this->fromPredicate(...),
            $this->queryPredicate(...),
        );

        // Never assign a sequence until every condition has passed.
        $this->connection->synchronize();
        if ([] !== $events) {
            $this->insertEvents($events);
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
            $params[] = (string) $event->occurredAt;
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
        $this->connection->execute($sql, $params)->await();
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
                occurredAt: Instant::parse((string) $row['occurred_at']),
                metadata: EventMetadataColumns::decode($row),
            );
        }

        return $events;
    }

    /** @return Future<LoadResult> */
    private function fetchBoundedEvents(StreamQuery $query, ?Checkpoint $from, Checkpoint $to, int $batchSize): Future
    {
        [$domainPredicate, $domainParams] = $this->queryPredicate($query);
        [$fromPredicate, $fromParams] = $this->fromPredicate($from);
        [$toPredicate, $toParams] = $this->toPredicate($to);
        $params = [...$fromParams, ...$toParams, ...$domainParams];

        $whereClause = $this->andPredicates($fromPredicate, $toPredicate, $domainPredicate);
        $params[] = $batchSize + 1;

        return $this->connection
            ->query(
                sprintf('SELECT e.sequence, e.xid, e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id, %s, e.occurred_at
                 FROM %s e
                 WHERE %s
                 ORDER BY e.sequence ASC
                 LIMIT ?', static::DOMAIN_COLUMNS, $this->eventsTable(), $whereClause),
                $params,
            )
            ->then(function (Rows $result) use ($to, $query, $from, $batchSize): LoadResult {
                $rows = $result->fetchAllAssociative();
                if (count($rows) <= $batchSize) {
                    return $this->loadResult($rows, $to, $query);
                }

                $rows = array_slice($rows, 0, $batchSize);

                return $this->loadResult(
                    $rows,
                    ($from ?? Checkpoint::beginning())->merge($to->through((int) $rows[$batchSize - 1]['sequence'])),
                    $query,
                    hasMore: true,
                );
            });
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
            array_map(static fn(array $row): int => (int) $row['xid'], $rows),
        );
    }

    protected function eventsTable(): string
    {
        return $this->tablePrefix . 'events';
    }

    /**
     * @return array{0: string, 1: list<int|string>}
     */
    private function fromPredicate(?Checkpoint $from, ?int $end = null): array
    {
        if (null === $from || [] === $from->snapshots) {
            return ['TRUE', []];
        }

        $predicate = [];
        $params = [];
        if (null !== $end) {
            $predicate[] = 'e.sequence <= ?';
            $params[] = $end;
        }
        foreach ($from->snapshots as $snapshot) {
            [$sql, $values] = $this->unseen($snapshot, $snapshot->through !== $end);
            $predicate[] = $sql;
            array_push($params, ...$values);
        }
        return [implode(' AND ', $predicate), $params];
    }

    /** @return array{string, list<int|string>} */
    private function unseen(TransactionSnapshot $snapshot, bool $includeTail): array
    {
        if (null === $snapshot->xmax) {
            return ['e.sequence > ?', [$snapshot->through]];
        }
        $params = [];
        $tail = '';
        if ($includeTail) {
            $tail = 'e.sequence > ? OR ';
            $params[] = $snapshot->through;
        }
        $sql = 'e.xid >= ?::xid8';
        $params[] = (string) $snapshot->xmax;
        if ([] !== $snapshot->inProgress) {
            $sql = '(' . $sql . ' OR e.xid = ANY(?::xid8[]))';
            $params[] = $this->transactionArrayLiteral($snapshot->inProgress);
        }
        if (null !== $snapshot->own) {
            $sql .= ' AND e.xid <> ?::xid8';
            $params[] = (string) $snapshot->own;
        }
        return ['(' . $tail . $sql . ')', $params];
    }

    /** @return array{string, list<int|string>} */
    private function toPredicate(Checkpoint $to): array
    {
        [$sql, $params] = $this->fromPredicate($to);
        return ['NOT (' . $sql . ')', $params];
    }

    /**
     * @param list<int> $transactionIds
     */
    private function transactionArrayLiteral(array $transactionIds): string
    {
        return sprintf('{%s}', implode(',', $transactionIds));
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
    private function captureCheckpoint(?Checkpoint $from, array $rows, bool $hasMore): Checkpoint
    {
        $checkpoint = $from ?? Checkpoint::beginning();
        if ([] === $rows) {
            return $checkpoint;
        }
        $last = $rows[array_key_last($rows)];
        [, $xmax, $active] = explode(':', (string) $rows[0]['snapshot']);
        $own = null === $last['own'] ? null : (int) $last['own'];
        $end = (int) $last['sequence'];
        // A complete catch-up also checked the tail of every older prefix.
        if (!$hasMore) {
            foreach ($checkpoint->snapshots as $prefix) {
                $end = max($end, $prefix->through);
            }
        }
        $snapshot = new TransactionSnapshot(
            $end,
            (int) $xmax,
            '' === $active ? [] : array_map('intval', explode(',', $active)),
            $own,
        );
        return $checkpoint->merge(new Checkpoint($snapshot));
    }
}
