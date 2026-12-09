<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\RefreshWork;

final readonly class PostgresCacheRefresh implements CacheRefresh
{
    private RefreshTracking $tracking;

    public function __construct(
        private Connection $connection,
    ) {
        $this->tracking = new RefreshTracking($this->receiptStatus(...), $connection->isTransactionActive(...));
    }

    public function tracking(): RefreshTracking
    {
        return $this->tracking;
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
    public function activate(string $id, string $family, string $key): bool
    {
        return $this->connection->transactional(function () use ($id, $family, $key): bool {
            $this->lockRouting([$family]);
            $created = $this->connection->executeStatement('INSERT INTO cache_refresh_work (id, family, work_key) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING', [
                $id,
                $family,
                $key,
            ]);
            if (1 === $created) {
                $this->invalidateInTransaction([['work' => $id]]);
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

    public function routingWorks(string|array $families): array
    {
        $families = (array) $families;
        $this->lockRouting($families);
        // Take a fresh READ COMMITTED snapshot after any concurrent layout change commits.
        /** @var list<array{id: string, family: string, work_key: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, family, work_key FROM cache_refresh_work WHERE family IN (?) ORDER BY id',
            [$families],
            [ArrayParameterType::STRING],
        );
    }

    public function lockRouting(array $families, bool $exclusive = false): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Routing locks require an active transaction.');
        }
        $lock = $exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
        $this->connection->executeQuery(
            "SELECT {$lock}(lock_id) FROM (
                SELECT DISTINCT hashtextextended(jsonb_build_array('cache-refresh-routing', family)::text, 0) AS lock_id
                FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS families(family) ORDER BY lock_id
            ) locks",
            [json_encode($families, JSON_THROW_ON_ERROR)],
        );
    }

    public function replace(string $family, array $ids, callable $plan): void
    {
        $this->connection->transactional(function () use ($family, $ids, $plan): void {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT work_key, encode(cursor, 'hex') AS cursor FROM cache_refresh_work
                 WHERE family = ? AND id IN (?) ORDER BY id FOR UPDATE",
                [$family, $ids],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
            if ([] === $rows || count($rows) !== count($ids)) {
                throw new \LogicException('Refresh topology changed.');
            }
            $cursors = [];
            foreach ($rows as $row) {
                $cursors[$row['work_key']] = null === $row['cursor'] ? null : pack('H*', $row['cursor']);
            }
            if (
                false !== $this->connection->fetchOne(
                    'SELECT 1 FROM cache_refresh_request WHERE work IN (?) AND tag IS NOT NULL LIMIT 1',
                    [$ids],
                    [ArrayParameterType::STRING],
                )
            ) {
                throw new \LogicException('Replacing tagged invalidations requires explicit routing.');
            }
            $new = $plan($cursors);
            if ([] === $new) {
                throw new \LogicException('Replacement requires a successor.');
            }
            $receipts = $this->connection->fetchOne(<<<'SQL'
                SELECT jsonb_agg(DISTINCT receipt)
                FROM cache_refresh_request r CROSS JOIN LATERAL jsonb_array_elements_text(r.receipts) AS receipt
                WHERE r.work IN (?)
                SQL, [$ids], [ArrayParameterType::STRING]);
            $this->connection->executeStatement(
                'DELETE FROM cache_refresh_request WHERE work IN (?)',
                [$ids],
                [ArrayParameterType::STRING],
            );
            $this->connection->executeStatement(
                'DELETE FROM cache_refresh_work WHERE id IN (?)',
                [$ids],
                [ArrayParameterType::STRING],
            );
            $targets = [];
            foreach ($new as $key => $cursor) {
                $id = bin2hex(random_bytes(16));
                $this->connection->executeStatement("INSERT INTO cache_refresh_work (id, family, work_key, cursor) VALUES (?, ?, ?, decode(?, 'hex'))", [
                    $id,
                    $family,
                    (string) $key,
                    null === $cursor ? null : bin2hex($cursor),
                ]);
                $targets[] = $id;
            }
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO cache_refresh_request (work, receipts)
                    SELECT work, CAST(? AS jsonb) FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS work
                    ORDER BY work
                    SQL,
                [$receipts, json_encode($targets, JSON_THROW_ON_ERROR)],
            );
        });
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

    /** @param array<array-key, RefreshWork> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $families, $this->tracking, $batchSize);
    }
}
