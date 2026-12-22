<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshQueue;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\UnitOfWork\DbalUnitOfWork;

final readonly class PostgresCacheRefresh implements CacheRefresh
{
    private RefreshQueue $pending;
    private RefreshTracking $tracking;
    private Connection $connection;

    public function __construct(
        private DbalUnitOfWork $unitOfWork,
    ) {
        $this->pending = new RefreshQueue($this);
        $this->connection = $unitOfWork->connection();
        $this->tracking = new RefreshTracking($this->receiptStatus(...), $this->connection->isTransactionActive(...));
    }

    private function joinWork(): void
    {
        if ($this->unitOfWork->isActive()) {
            $this->unitOfWork->ensureTransaction();
        }
    }

    public function pending(): RefreshQueue
    {
        return $this->pending;
    }

    public function tracking(): RefreshTracking
    {
        return $this->tracking;
    }

    public function isUpToDate(string $id): bool
    {
        return false !== $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM cache_refresh_work w
            WHERE w.id = ? AND w.cursor IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM cache_refresh_request r WHERE r.work = w.id)
            SQL, [$id]);
    }

    public function hasCompletedTraversal(string $id): bool
    {
        return false !== $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM cache_refresh_work w
            WHERE w.id = ? AND w.cursor IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM cache_refresh_request r WHERE r.work = w.id AND r.continuation
              )
            SQL, [$id]);
    }

    /** Read the traversal cursor without taking a worker lock. */
    public function loadCursor(string $id): ?string
    {
        /** @var string|false|null $cursor */
        $cursor = $this->connection->fetchOne("SELECT encode(cursor, 'hex') FROM cache_refresh_work WHERE id = ?", [
            $id,
        ]);
        if (false === $cursor) {
            throw new \LogicException('The refresh work is not registered: ' . $id);
        }

        return null === $cursor ? null : pack('H*', $cursor);
    }

    public function loadCursors(string $id, array $tags): array
    {
        // A null tag identifies the global row, even when its cursor is null.
        /** @var list<array{tag: ?string, cursor: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT NULL AS tag, encode(cursor, 'hex') AS cursor FROM cache_refresh_work WHERE id = ?
             UNION ALL
             SELECT tag, encode(cursor, 'hex') FROM cache_refresh_tag_cursor WHERE work = ? AND tag IN (?)",
            [$id, $id, $tags],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING],
        );
        if ([] === $rows) {
            throw new \LogicException('The refresh work is not registered: ' . $id);
        }
        $global = null;
        $local = [];
        foreach ($rows as $row) {
            if (null === $row['tag']) {
                $global = null === $row['cursor'] ? null : pack('H*', $row['cursor']);
            } else {
                $local[$row['tag']] = pack('H*', (string) $row['cursor']);
            }
        }
        return [$global, $local];
    }

    public function lockTags(array $targets): void
    {
        if ([] === $targets) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Tag locks require an active transaction.');
        }
        $this->connection->executeQuery(self::LOCK_TAGS, [json_encode($targets, JSON_THROW_ON_ERROR)]);
    }

    private const string LOCK_TAGS = <<<'SQL'
        SELECT pg_advisory_xact_lock(lock_id) FROM (
            SELECT DISTINCT hashtextextended(jsonb_build_array('cache-refresh-tag', work, tag)::text, 0) AS lock_id
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS targets(work text, tag text) ORDER BY lock_id
        ) locks
        SQL;

    public function tagCursors(string $work, array $tags): array
    {
        /** @var array<array-key, string> $cursors */
        $cursors = $this->connection->fetchAllKeyValue(
            "SELECT tag, encode(cursor, 'hex') FROM cache_refresh_tag_cursor WHERE work = ? AND tag IN (?)",
            [$work, $tags],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
        return array_map(static fn(string $cursor): string => pack('H*', $cursor), $cursors);
    }

    public function saveTagCursors(string $work, array $cursors): void
    {
        if ([] === $cursors) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Saving tag cursors requires an active transaction.');
        }
        if (1 === count($cursors)) {
            $tag = array_key_first($cursors);
            $cursor = $cursors[$tag];
            if (null === $cursor) {
                $this->connection->executeStatement('DELETE FROM cache_refresh_tag_cursor WHERE work = ? AND tag = ?', [
                    $work,
                    (string) $tag,
                ]);
            } else {
                $this->connection->executeStatement(
                    "INSERT INTO cache_refresh_tag_cursor (work, tag, cursor) VALUES (?, ?, decode(?, 'hex'))
                     ON CONFLICT (work, tag) DO UPDATE SET cursor = EXCLUDED.cursor",
                    [$work, (string) $tag, bin2hex($cursor)],
                );
            }
            return;
        }
        $values = array_map(static fn(?string $cursor): ?string => null === $cursor
            ? null
            : bin2hex($cursor), $cursors);
        $this->connection->executeStatement(
            <<<'SQL'
                WITH changes AS (
                    SELECT key AS tag, value AS cursor FROM jsonb_each_text(CAST(? AS jsonb))
                ), removed AS (
                    DELETE FROM cache_refresh_tag_cursor saved USING changes
                    WHERE saved.work = ? AND saved.tag = changes.tag AND changes.cursor IS NULL
                )
                INSERT INTO cache_refresh_tag_cursor (work, tag, cursor)
                SELECT ?, tag, decode(cursor, 'hex') FROM changes WHERE cursor IS NOT NULL
                ON CONFLICT (work, tag) DO UPDATE SET cursor = EXCLUDED.cursor
                SQL,
            [json_encode((object) $values, JSON_THROW_ON_ERROR), $work, $work],
        );
    }

    public function scheduleTraversals(array $works): void
    {
        if ([] === $works) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Scheduling traversal requires an active transaction.');
        }
        $this->connection->executeStatement(
            'INSERT INTO cache_refresh_request (work)
             SELECT DISTINCT id FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS id ORDER BY id',
            [json_encode($works, JSON_THROW_ON_ERROR)],
        );
    }

    /** @return ?array{expected: list<string>, pending: list<string>} */
    private function receiptStatus(string $id): ?array
    {
        /** @var array{expected: string, pending: string}|false $row */
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT receipt.families AS expected, (
                    SELECT COALESCE(jsonb_agg(DISTINCT w.family), '[]'::jsonb)
                    FROM cache_refresh_request r JOIN cache_refresh_work w ON w.id = r.work
                    WHERE r.receipts IS NOT NULL AND r.receipts @> CAST(? AS jsonb)
                ) AS pending
                FROM cache_refresh_receipt receipt WHERE receipt.id = ?
                SQL,
            [json_encode([$id], JSON_THROW_ON_ERROR), $id],
        );
        if (false === $row) {
            return null;
        }

        /** @var list<string> $expected */
        $expected = json_decode($row['expected'], true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $pending */
        $pending = json_decode($row['pending'], true, flags: JSON_THROW_ON_ERROR);

        return ['expected' => $expected, 'pending' => $pending];
    }

    /** Registering the same work again preserves its cursor and pending work. */
    public function activate(string $id, string $family, string $key, bool $schedule = true): bool
    {
        $this->joinWork();
        return $this->connection->transactional(function () use ($id, $family, $key, $schedule): bool {
            $created = $this->connection->executeStatement('INSERT INTO cache_refresh_work (id, family, work_key) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING', [
                $id,
                $family,
                $key,
            ]);
            if (1 === $created) {
                if ($schedule) {
                    $this->invalidateInTransaction([['work' => $id]]);
                }
            } elseif (
                false === $this->connection->fetchOne('SELECT id FROM cache_refresh_work WHERE id = ? AND family = ? AND work_key = ?', [
                    $id,
                    $family,
                    $key,
                ])
            ) {
                throw new \LogicException('The work ID already belongs to a different family or key.');
            }
            return 1 === $created;
        });
    }

    public function ensureWorks(array $instances, array $locks = []): array
    {
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Registering refresh instances requires an active transaction.');
        }
        $pending = [];
        foreach ($instances as $instance) {
            $previous = $pending[$instance->id] ?? null;
            if (null !== $previous && ($previous->family !== $instance->family || $previous->key !== $instance->key)) {
                throw new \LogicException('Conflicting refresh identities for work ' . $instance->id);
            }
            $pending[$instance->id] = $instance;
        }
        $lookup = 'SELECT id, family, work_key FROM cache_refresh_work WHERE id IN (?)';
        $parameters = [array_keys($pending)];
        $types = [ArrayParameterType::STRING];
        if ([] !== $locks) {
            // Fixed identities are immutable. Lock in the lookup only when all works already exist.
            // Otherwise register missing works first to preserve lock order across producers.
            $lookup =
                'WITH registered AS MATERIALIZED ('
                . $lookup
                . '), acquired AS ('
                . self::LOCK_TAGS
                . ' WHERE (SELECT count(*) FROM registered) = ?)
                SELECT registered.* FROM registered CROSS JOIN (SELECT count(*) FROM acquired) locked';
            $parameters[] = json_encode($locks, JSON_THROW_ON_ERROR);
            $parameters[] = count($pending);
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::INTEGER;
        }
        $existing = $this->connection->fetchAllAssociative($lookup, $parameters, $types);
        foreach ($existing as $row) {
            $instance = $pending[$row['id']];
            if ($row['family'] !== $instance->family || $row['work_key'] !== $instance->key) {
                throw new \LogicException('The work ID already belongs to a different family or key.');
            }
            unset($pending[$row['id']]);
        }
        if ([] === $pending) {
            return [];
        }

        /** @var list<string> $created */
        $created = $this->connection->fetchFirstColumn(
            <<<'SQL'
                INSERT INTO cache_refresh_work (id, family, work_key)
                SELECT id, family, key
                FROM jsonb_to_recordset(CAST(? AS jsonb)) AS targets(id text, family text, key text)
                ORDER BY id
                ON CONFLICT (id) DO NOTHING
                RETURNING id
                SQL,
            [json_encode(array_values($pending), JSON_THROW_ON_ERROR)],
        );
        $result = array_fill_keys($created, true);
        // Check a competing registration in a fresh READ COMMITTED snapshot.
        foreach (array_diff_key($pending, $result) as $instance) {
            $this->activate($instance->id, $instance->family, $instance->key, schedule: false);
        }
        $this->lockTags($locks);
        return $result;
    }

    public function coverByInitialTraversal(array $instances): array
    {
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('An initial traversal requires the source transaction.');
        }
        $ids = array_column($instances, 'id');
        $rows = $this->initialTraversals($ids);
        // Only a new or missing identity needs registration and a state transition.
        if (count($rows) !== count($instances) || in_array('new', array_column($rows, 'initial_traversal'), true)) {
            $this->ensureWorks($instances);
            $this->connection->executeStatement(<<<'SQL'
                UPDATE cache_refresh_work SET initial_traversal = 'pending'
                WHERE id IN (
                    SELECT id FROM cache_refresh_work WHERE id IN (?) AND initial_traversal = 'new'
                    ORDER BY id FOR NO KEY UPDATE
                )
                SQL, [$ids], [ArrayParameterType::STRING]);
            $rows = $this->initialTraversals($ids);
        }
        $byId = array_column($instances, null, 'id');
        $covered = [];
        $schedule = [];
        $attach = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $instance = $byId[$id];
            if ($instance->family !== $row['family'] || $instance->key !== $row['work_key']) {
                throw new \LogicException('The work ID already belongs to a different family or key.');
            }
            if (null === $row['locked']) {
                continue;
            }
            $covered[$id] = true;
            if (null === $row['request']) {
                $schedule[] = ['work' => $id];
            } else {
                $attach[] = ['work' => $id, 'request' => (string) $row['request']];
            }
        }
        $this->invalidateInTransaction($schedule);
        $captures = $this->tracking->activeCaptures();
        if ([] !== $attach && [] !== $captures) {
            $this->invalidateTracked($attach, $captures);
        }
        return $covered;
    }

    /** @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    private function initialTraversals(array $ids): array
    {
        // Only pending works need a shared lock to keep the worker out until source commit.
        // Skip a reserved work so writes racing the first page become durable corrections.
        return $this->connection->fetchAllAssociative(<<<'SQL'
            WITH pending AS (
                SELECT id FROM cache_refresh_work WHERE id IN (?) AND initial_traversal = 'pending'
                ORDER BY id FOR SHARE SKIP LOCKED
            )
            SELECT w.id, w.family, w.work_key, w.initial_traversal, p.id AS locked, (
                SELECT min(r.id) FROM cache_refresh_request r WHERE r.work = p.id AND r.tag IS NULL
            ) AS request
            FROM cache_refresh_work w LEFT JOIN pending p ON p.id = w.id WHERE w.id IN (?)
            SQL, [$ids, $ids], [ArrayParameterType::STRING, ArrayParameterType::STRING]);
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void
    {
        if ([] === $targets) {
            return;
        }

        $this->joinWork();
        $this->connection->transactional(fn() => $this->invalidateInTransaction($targets));
    }

    public function invalidateInTransaction(array $targets): void
    {
        if ([] === $targets) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $captures = $this->tracking->activeCaptures();
        if ([] !== $captures) {
            $this->invalidateTracked($targets, $captures);

            return;
        }
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO cache_refresh_request (work, tag)
                SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
                ORDER BY work, tag
                SQL,
            [json_encode($targets, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * @param list<array{work: string, tag?: ?string, request?: string}> $targets
     * @param array<string, non-empty-list<string>> $captures
     */
    private function invalidateTracked(array $targets, array $captures): void
    {
        $recorded = $this->connection->fetchFirstColumn(
            <<<'SQL'
                WITH targets AS (
                    SELECT DISTINCT work, tag, request
                    FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text, request bigint)
                ), captures AS (
                    SELECT key AS id, value AS families FROM jsonb_each(CAST(? AS jsonb))
                ), matched AS (
                    SELECT DISTINCT w.id AS work, c.id, c.families
                    FROM targets t JOIN cache_refresh_work w ON w.id = t.work
                    JOIN captures c ON jsonb_exists(c.families, w.family)
                ), recorded AS (
                    INSERT INTO cache_refresh_receipt (id, families)
                    SELECT DISTINCT id, families FROM matched ORDER BY id
                    ON CONFLICT (id) DO NOTHING
                ), grouped AS (
                    SELECT work, jsonb_agg(id) AS receipts FROM matched GROUP BY work
                ), attached AS (
                    UPDATE cache_refresh_request r
                    SET receipts = coalesce(r.receipts, '[]'::jsonb) || grouped.receipts
                    FROM targets t JOIN grouped USING (work) WHERE r.id = t.request
                ), inserted AS (
                    INSERT INTO cache_refresh_request (work, tag, receipts)
                    SELECT t.work, t.tag, grouped.receipts
                    FROM targets t LEFT JOIN grouped USING (work)
                    WHERE t.request IS NULL ORDER BY t.work, t.tag
                )
                SELECT DISTINCT id FROM matched
                SQL,
            [json_encode($targets, JSON_THROW_ON_ERROR), json_encode($captures, JSON_THROW_ON_ERROR)],
        );
        foreach ($recorded as $id) {
            $this->tracking->record((string) $id);
        }
    }

    /**
     * @param array<array-key, TargetedRefresh|Traversal> $families
     * @param array<array-key, list<string>> $dependencies
     */
    public function worker(array $families, int $batchSize = 100, array $dependencies = []): RefreshWorker
    {
        return new RefreshWorker($this->unitOfWork, $families, $this, $batchSize, $dependencies);
    }
}
