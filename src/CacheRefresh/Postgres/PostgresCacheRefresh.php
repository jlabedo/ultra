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

final readonly class PostgresCacheRefresh implements CacheRefresh
{
    private RefreshQueue $pending;
    private RefreshTracking $tracking;

    public function __construct(
        private Connection $connection,
    ) {
        $this->pending = new RefreshQueue($this);
        $this->tracking = new RefreshTracking($this->receiptStatus(...), $connection->isTransactionActive(...));
    }

    public function pending(): RefreshQueue
    {
        return $this->pending;
    }

    public function tracking(): RefreshTracking
    {
        return $this->tracking;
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

    public function lockTags(array $targets): void
    {
        if ([] === $targets) {
            return;
        }
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Tag locks require an active transaction.');
        }
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(lock_id) FROM (
                SELECT DISTINCT hashtextextended(jsonb_build_array('cache-refresh-tag', work, tag)::text, 0) AS lock_id
                FROM jsonb_to_recordset(CAST(? AS jsonb)) AS targets(work text, tag text) ORDER BY lock_id
            ) locks", [json_encode($targets, JSON_THROW_ON_ERROR)]);
    }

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
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Saving tag cursors requires an active transaction.');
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

    public function ensureWorks(array $instances): array
    {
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
        $existing = $this->connection->fetchAllAssociative(
            'SELECT id, family, work_key FROM cache_refresh_work WHERE id IN (?)',
            [array_keys($pending)],
            [ArrayParameterType::STRING],
        );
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
        return $result;
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets): void
    {
        if ([] === $targets) {
            return;
        }

        $this->connection->transactional(fn() => $this->invalidateInTransaction($targets));
    }

    public function invalidateInTransaction(array $targets): void
    {
        if ([] === $targets) {
            return;
        }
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
     * @param list<array{work: string, tag?: ?string}> $targets
     * @param array<string, non-empty-list<string>> $captures
     */
    private function invalidateTracked(array $targets, array $captures): void
    {
        $recorded = $this->connection->fetchFirstColumn(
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
        );
        foreach ($recorded as $id) {
            $this->tracking->record((string) $id);
        }
    }

    /** @param array<array-key, TargetedRefresh|Traversal> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $families, $this, $batchSize);
    }
}
