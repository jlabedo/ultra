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
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamRead;
use Ultra\EventStore\TransactionSnapshot;
use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\InlineLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Time\Instant;

/** @internal Shared journal reads, checkpointing and transactional appends. */
abstract class PostgresEventStore implements EventStore
{
    // Planning a separate query pays off only across large gaps in the journal.
    private const int IDENTIFIER_SPLIT_DISTANCE = 5_000;

    protected const string IDENTIFIER_SEQUENCE = 'e.sequence';
    private const string DOMAIN_COLUMNS = 'array_to_json(e.domain_ids) AS domain_ids';

    protected function insertSql(string $insert): string
    {
        return $insert;
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    abstract protected function queryPredicate(StreamQuery $query): array;

    protected function identifierKey(string $name): string
    {
        // Escape only the key. Everything after the first separator belongs to the value.
        return strtr($name, ['%' => '%25', '=' => '%3D']) . '=';
    }

    /** @param array<array-key, string> $values PHP converts numeric dimension names to integer keys. */
    protected function encodeDomainIds(array $values): string
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs[] = $this->identifierKey((string) $key) . $value;
        }

        return new ArrayCodec()->encode($pairs);
    }

    /**
     * @param list<string> $stored
     * @return array<string, string>
     */
    private function decodeDomainIds(array $stored): array
    {
        $ids = [];
        foreach ($stored as $pair) {
            [$key, $value] = explode('=', $pair, 2);
            $ids[strtr($key, ['%25' => '%', '%3D' => '='])] = $value;
        }

        return $ids;
    }

    /** @return array{string, string} Journal source SQL and its identifier name parameter. */
    abstract protected function identifierSource(string $name): array;

    /** @return array{string, string, list<string>}|null Late scan and ordered tail filters, or null for separate queries. */
    abstract protected function identifierFilters(IdentifierPartition $partition): ?array;

    public function __construct(
        protected readonly Connection $connection,
        protected readonly string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly LockStrategy $lockStrategy = new BucketLockStrategy(),
        private readonly int $defaultBatchSize = EventStore::DEFAULT_BATCH_SIZE,
    ) {
        if ($defaultBatchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }
    }

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        ?int $batchSize = null,
    ): LoadResult {
        $batchSize ??= $this->defaultBatchSize;
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return new LoadResult(
                [],
                $to ?? $from ?? Checkpoint::beginning(),
                $query,
                sequences: [],
                transactionIds: [],
            );
        }

        return null === $to
            ? $this->fetchCapturedEvents($query, $from, $batchSize)
            : $this->fetchBoundedEvents($query, $from, $to, $batchSize);
    }

    public function loadMany(array $reads, ?int $batchSize = null): array
    {
        $limit = StreamRead::pageSize(count($reads), $batchSize, $this->defaultBatchSize);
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
     * @param non-empty-list<StreamRead> $reads
     * @return array<int, list<array<string, mixed>>>|null
     */
    private function identifierPages(array $reads, int $limit): ?array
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
        $types = [];
        $rows = [];
        foreach ($this->identifierGroups($positions) as $slots) {
            if (1 === count($slots)) {
                $slot = $slots[0];
                $read = $reads[$slot];
                [$sql, $values, $bindings] = $this->captureQuery($read->query, $read->from, $limit, $slot);
            } else {
                [$sql, $values, $bindings] = $this->identifierQuery($reads, $slots, $name, $filters, $limit);
            }
            if ((count($params) + count($values)) > 65_535) {
                // Try one cursor group before falling back to separately bounded statements.
                [$sql, $params, $types] = $this->identifierQuery($reads, array_keys($reads), $name, $filters, $limit);
                if (count($params) > 65_535) {
                    return null;
                }
                $queries = [$sql];
                break;
            }
            $queries[] = '(' . $sql . ')';
            array_push($params, ...$values);
            array_push($types, ...$bindings);
        }
        $this->readPages($queries, $params, $types, $rows);
        return $rows;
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
     * @return array{string, list<int|string>, list<ParameterType>}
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
        [$source, $sourceKey] = $this->identifierSource($name);
        $sequence = static::IDENTIFIER_SEQUENCE;
        $domain = self::DOMAIN_COLUMNS;
        $table = $this->eventsTable();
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
                JOIN inputs r ON (CAST(? AS text) || r.identifier) = ANY(e.domain_ids)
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
            $this->identifierKey($name),
            $sourceKey,
            $minAfter,
            ...$filterParams,
            $limit + 1,
            $limit + 1,
            $limit + 1,
        ];
        $types = array_map(static fn(int|string $value): ParameterType => is_int($value)
            ? ParameterType::INTEGER
            : ParameterType::STRING, $params);
        return [$sql, $params, $types];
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
        $sql = $this->withSnapshot(implode(' UNION ALL ', $queries), true);
        foreach ($this->connection->executeQuery($sql, $params, $types)->iterateAssociative() as $row) {
            $rows[(int) $row['slot']][] = $row;
        }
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

    private function fetchCapturedEvents(StreamQuery $query, ?Checkpoint $from, int $batchSize): LoadResult
    {
        [$sql, $params, $types] = $this->captureQuery($query, $from, $batchSize);
        $rows = $this->connection
            ->executeQuery($this->withSnapshot($sql, false), $params, $types)
            ->fetchAllAssociative();
        return $this->capturedPage($rows, $query, $from, $batchSize);
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    private function captureQuery(StreamQuery $query, ?Checkpoint $from, int $batchSize, ?int $slot = null): array
    {
        [$domain, $values, $bindings] = $this->queryPredicate($query);
        $select = sprintf(
            'SELECT %se.sequence, e.xid,
                    e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id,
                    %s, e.occurred_at
             FROM %s e',
            null === $slot ? '' : $slot . ' AS slot, ',
            self::DOMAIN_COLUMNS,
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
        $types = [ParameterType::INTEGER, ...$bindings, ParameterType::INTEGER];
        if (!$transactional) {
            return [$sql, $params, $types];
        }
        [$late, $lateParams, $lateTypes] = $this->fromPredicate($from, $end);
        return [
            "({$sql}) UNION ALL ({$select} WHERE ({$late}) AND ({$domain}) ORDER BY e.sequence LIMIT ?) ORDER BY sequence LIMIT ?",
            [...$params, ...$lateParams, ...$values, $batchSize + 1, $batchSize + 1],
            [...$types, ...$lateTypes, ...$bindings, ParameterType::INTEGER, ParameterType::INTEGER],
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

            if ([] !== $events) {
                $this->insertEvents($events);
            }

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
            $rows[] = '?::text, ?::timestamptz, ?::jsonb, ?::uuid, ?::uuid, ?::uuid, ?::jsonb, ?::text[]';
            $params[] = $event->eventType;
            $params[] = (string) $event->occurredAt;
            $params[] = json_encode($event->payload, JSON_THROW_ON_ERROR);
            array_push($params, ...EventMetadataColumns::encode($event->metadata));
            $params[] = $this->encodeDomainIds($event->domainIds);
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
            /** @var list<string> $stored */
            $stored = json_decode((string) $row['domain_ids'], true, 512, JSON_THROW_ON_ERROR);
            $events[] = new Event(
                eventType: (string) $row['event_type'],
                payload: $payload,
                domainIds: $this->decodeDomainIds($stored),
                occurredAt: Instant::parse((string) $row['occurred_at']),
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
                sprintf('SELECT e.sequence, e.xid, e.event_type, e.payload, e.metadata, e.message_id, e.correlation_id, e.causation_id, %s, e.occurred_at
                 FROM %s e
                 WHERE %s
                 ORDER BY e.sequence ASC
                 LIMIT ?', self::DOMAIN_COLUMNS, $this->eventsTable(), $whereClause),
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
            ($from ?? Checkpoint::beginning())->merge($to->through((int) $rows[$batchSize - 1]['sequence'])),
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
            array_map(static fn(array $row): int => (int) $row['xid'], $rows),
        );
    }

    protected function eventsTable(): string
    {
        return $this->tablePrefix . 'events';
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    private function fromPredicate(?Checkpoint $from, ?int $end = null): array
    {
        if (null === $from || [] === $from->snapshots) {
            return ['TRUE', [], []];
        }

        $predicate = [];
        $params = [];
        $types = [];
        if (null !== $end) {
            $predicate[] = 'e.sequence <= ?';
            $params[] = $end;
            $types[] = ParameterType::INTEGER;
        }
        foreach ($from->snapshots as $snapshot) {
            [$sql, $values, $bindings] = $this->unseen($snapshot, $snapshot->through !== $end);
            $predicate[] = $sql;
            array_push($params, ...$values);
            array_push($types, ...$bindings);
        }
        return [implode(' AND ', $predicate), $params, $types];
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    private function unseen(TransactionSnapshot $snapshot, bool $includeTail): array
    {
        if (null === $snapshot->xmax) {
            return ['e.sequence > ?', [$snapshot->through], [ParameterType::INTEGER]];
        }
        $params = [];
        $types = [];
        $tail = '';
        if ($includeTail) {
            $tail = 'e.sequence > ? OR ';
            $params[] = $snapshot->through;
            $types[] = ParameterType::INTEGER;
        }
        $sql = 'e.xid >= ?::xid8';
        $params[] = (string) $snapshot->xmax;
        $types[] = ParameterType::STRING;
        if ([] !== $snapshot->inProgress) {
            $sql = '(' . $sql . ' OR e.xid = ANY(?::xid8[]))';
            $params[] = $this->transactionArrayLiteral($snapshot->inProgress);
            $types[] = ParameterType::STRING;
        }
        if (null !== $snapshot->own) {
            $sql .= ' AND e.xid <> ?::xid8';
            $params[] = (string) $snapshot->own;
            $types[] = ParameterType::STRING;
        }
        return ['(' . $tail . $sql . ')', $params, $types];
    }

    /** @return array{string, list<int|string>, list<ParameterType>} */
    private function toPredicate(Checkpoint $to): array
    {
        [$sql, $params, $types] = $this->fromPredicate($to);
        return ['NOT (' . $sql . ')', $params, $types];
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
