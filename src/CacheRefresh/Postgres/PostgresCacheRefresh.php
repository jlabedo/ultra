<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshQueue;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\Dbal\Connection;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\UnitOfWork\UnitOfWork;

final readonly class PostgresCacheRefresh implements CacheRefresh
{
    private RefreshQueue $pending;
    private RefreshTracking $tracking;
    private UnitOfWork $unitOfWork;

    public function __construct(
        private Connection $connection,
        ?UnitOfWork $unitOfWork = null,
    ) {
        $this->unitOfWork = $unitOfWork ?? new UnitOfWork([], $connection->transactions());
        $this->pending = new RefreshQueue($this);
        $this->tracking = new RefreshTracking(
            $this->receiptStatus(...),
            $this->connection->transactions()->isTransactionActive(...),
        );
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
        return false !== $this->connection->query(<<<'SQL'
            SELECT 1 FROM cache_refresh_work w
            WHERE w.id = ? AND w.cursor IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM cache_refresh_request r WHERE r.work = w.id)
            SQL, [$id])->await()->fetchOne();
    }

    public function hasCompletedTraversal(string $id): bool
    {
        return false !== $this->connection->query(<<<'SQL'
            SELECT 1 FROM cache_refresh_work w
            WHERE w.id = ? AND w.cursor IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM cache_refresh_request r WHERE r.work = w.id AND r.continuation
              )
            SQL, [$id])->await()->fetchOne();
    }

    /** Read the traversal cursor without taking a worker lock. */
    public function loadCursor(string $id): ?string
    {
        /** @var string|false|null $cursor */
        $cursor = $this->connection
            ->query("SELECT encode(cursor, 'hex') FROM cache_refresh_work WHERE id = ?", [
                $id,
            ])
            ->await()
            ->fetchOne();
        if (false === $cursor) {
            throw new \LogicException('The refresh work is not registered: ' . $id);
        }

        return null === $cursor ? null : pack('H*', $cursor);
    }

    public function loadCursors(string $id, array $tags): array
    {
        // A null tag identifies the global row, even when its cursor is null.
        /** @var list<array{tag: ?string, cursor: ?string}> $rows */
        $rows = $this->connection
            ->query(
                "SELECT NULL AS tag, encode(cursor, 'hex') AS cursor FROM cache_refresh_work WHERE id = ?
             UNION ALL
             SELECT tag, encode(cursor, 'hex') FROM cache_refresh_tag_cursor WHERE work = ? AND tag = ANY(?::text[])",
                [$id, $id, new ArrayCodec()->encode($tags)],
            )
            ->await()
            ->fetchAllAssociative();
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
        $this->submitTagLocks($targets);
        $this->connection->synchronize();
    }

    /** @param list<array{work: string, tag: string}> $targets */
    private function submitTagLocks(array $targets): void
    {
        $this->joinWork();
        if (!$this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Tag locks require an active transaction.');
        }
        $this->connection->query(self::LOCK_TAGS, [json_encode($targets, JSON_THROW_ON_ERROR)]);
    }

    private const string LOCK_TAGS = <<<'SQL'
        SELECT pg_advisory_xact_lock(lock_id) FROM (
            SELECT DISTINCT hashtextextended(jsonb_build_array('cache-refresh-tag', work, tag)::text, 0) AS lock_id
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS targets(work text, tag text) ORDER BY lock_id
        ) locks
        SQL;

    public function tagCursors(string $work, array $tags, bool $lock = false): array
    {
        if ([] === $tags) {
            return [];
        }
        $sql = "SELECT tag, encode(cursor, 'hex') FROM cache_refresh_tag_cursor WHERE work = ? AND tag = ANY(?::text[])";
        $params = [$work, new ArrayCodec()->encode($tags)];
        if ($lock) {
            $targets = array_map(static fn(string $tag): array => ['work' => $work, 'tag' => $tag], $tags);
            $this->submitTagLocks($targets);
        }
        // A separate statement sees commits made while waiting for the ordered locks.
        $result = $this->connection->query($sql, $params)->await();
        $cursors = [];
        foreach ($result->fetchAllNumeric() as [$tag, $cursor]) {
            $cursors[$tag] = pack('H*', (string) $cursor);
        }
        return $cursors;
    }

    public function saveTagCursors(string $work, array $cursors): void
    {
        if ([] === $cursors) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Saving tag cursors requires an active transaction.');
        }
        if (1 === count($cursors)) {
            $tag = array_key_first($cursors);
            $cursor = $cursors[$tag];
            if (null === $cursor) {
                $this->connection
                    ->execute('DELETE FROM cache_refresh_tag_cursor WHERE work = ? AND tag = ?', [
                        $work,
                        (string) $tag,
                    ])
                    ->await();
            } else {
                $this->connection
                    ->execute("INSERT INTO cache_refresh_tag_cursor (work, tag, cursor) VALUES (?, ?, decode(?, 'hex'))
                     ON CONFLICT (work, tag) DO UPDATE SET cursor = EXCLUDED.cursor", [
                        $work,
                        (string) $tag,
                        bin2hex($cursor),
                    ])
                    ->await();
            }
            return;
        }
        $values = array_map(static fn(?string $cursor): ?string => null === $cursor
            ? null
            : bin2hex($cursor), $cursors);
        $this->connection
            ->execute(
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
            )
            ->await();
    }

    public function scheduleTraversals(array $works): void
    {
        if ([] === $works) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Scheduling traversal requires an active transaction.');
        }
        $this->connection
            ->execute(
                'INSERT INTO cache_refresh_request (work)
             SELECT DISTINCT id FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS id ORDER BY id',
                [json_encode($works, JSON_THROW_ON_ERROR)],
            )
            ->await();
    }

    /** @return ?array{expected: list<string>, pending: list<string>} */
    private function receiptStatus(string $id): ?array
    {
        /** @var array{expected: string, pending: string}|false $row */
        $row = $this->connection
            ->query(
                <<<'SQL'
                    SELECT receipt.families AS expected, (
                        SELECT COALESCE(jsonb_agg(DISTINCT w.family), '[]'::jsonb)
                        FROM cache_refresh_request r JOIN cache_refresh_work w ON w.id = r.work
                        WHERE r.receipts IS NOT NULL AND r.receipts @> CAST(? AS jsonb)
                    ) AS pending
                    FROM cache_refresh_receipt receipt WHERE receipt.id = ?
                    SQL,
                [json_encode([$id], JSON_THROW_ON_ERROR), $id],
            )
            ->await()
            ->fetchAssociative();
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
        return $this->connection->atomic(function () use ($id, $family, $key, $schedule): bool {
            $created = $this->connection
                ->execute('INSERT INTO cache_refresh_work (id, family, work_key) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING', [
                    $id,
                    $family,
                    $key,
                ])
                ->await();
            if (1 === $created) {
                if ($schedule) {
                    $this->invalidateInTransaction([['work' => $id]]);
                }
            } elseif (
                false === $this->connection->query('SELECT id FROM cache_refresh_work WHERE id = ? AND family = ? AND work_key = ?', [
                    $id,
                    $family,
                    $key,
                ])->await()->fetchOne()
            ) {
                throw new \LogicException('The work ID already belongs to a different family or key.');
            }
            return 1 === $created;
        });
    }

    public function ensureWorks(array $instances, array $locks = []): array
    {
        $this->joinWork();
        if (!$this->connection->transactions()->isTransactionActive()) {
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
        $lookup = 'SELECT id, family, work_key FROM cache_refresh_work WHERE id = ANY(?::text[])';
        $parameters = [new ArrayCodec()->encode(array_map(strval(...), array_keys($pending)))];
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
        }
        $existing = $this->connection->query($lookup, $parameters)->await()->fetchAllAssociative();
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
        $created = array_column(
            $this->connection
                ->query(
                    <<<'SQL'
                        INSERT INTO cache_refresh_work (id, family, work_key)
                        SELECT id, family, key
                        FROM jsonb_to_recordset(CAST(? AS jsonb)) AS targets(id text, family text, key text)
                        ORDER BY id
                        ON CONFLICT (id) DO NOTHING
                        RETURNING id
                        SQL,
                    [json_encode(array_values($pending), JSON_THROW_ON_ERROR)],
                )
                ->await()
                ->fetchAllNumeric(),
            0,
        );
        $result = array_fill_keys($created, true);
        // Check a competing registration in a fresh READ COMMITTED snapshot.
        foreach (array_diff_key($pending, $result) as $instance) {
            $this->activate($instance->id, $instance->family, $instance->key, schedule: false);
        }
        $this->lockTags($locks);
        return $result;
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void
    {
        if ([] === $targets) {
            return;
        }

        $this->joinWork();
        $this->connection->atomic(fn() => $this->invalidateInTransaction($targets));
    }

    public function invalidateInTransaction(array $targets): void
    {
        if ([] === $targets) {
            return;
        }
        $this->joinWork();
        if (!$this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $captures = $this->tracking->activeCaptures();
        if ([] !== $captures) {
            $this->invalidateTracked($targets, $captures);

            return;
        }
        $this->connection
            ->execute(
                <<<'SQL'
                    INSERT INTO cache_refresh_request (work, tag)
                    SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
                    ORDER BY work, tag
                    SQL,
                [json_encode($targets, JSON_THROW_ON_ERROR)],
            )
            ->await();
    }

    /**
     * @param list<array{work: string, tag?: ?string}> $targets
     * @param array<string, non-empty-list<string>> $captures
     */
    private function invalidateTracked(array $targets, array $captures): void
    {
        $recorded = array_column(
            $this->connection
                ->query(
                    <<<'SQL'
                        WITH targets AS (
                            SELECT DISTINCT work, tag
                            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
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
                        ), inserted AS (
                            INSERT INTO cache_refresh_request (work, tag, receipts)
                            SELECT t.work, t.tag, grouped.receipts
                            FROM targets t LEFT JOIN (
                                SELECT work, jsonb_agg(id) AS receipts FROM matched GROUP BY work
                            ) grouped USING (work)
                            ORDER BY t.work, t.tag
                        )
                        SELECT DISTINCT id FROM matched
                        SQL,
                    [json_encode($targets, JSON_THROW_ON_ERROR), json_encode($captures, JSON_THROW_ON_ERROR)],
                )
                ->await()
                ->fetchAllNumeric(),
            0,
        );
        foreach ($recorded as $id) {
            $this->tracking->record((string) $id);
        }
    }

    /** @param array<array-key, TargetedRefresh|Traversal> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $this->unitOfWork, $families, $this, $batchSize);
    }
}
