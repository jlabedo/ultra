<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\OfflineRefreshWork;
use Ultra\CacheRefresh\RefreshTraversal;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\SignedRefreshWork;
use Ultra\CacheRefresh\SynchronousCacheRefresh;
use Ultra\MessageHandling\Async\AsyncMessageSender;

final readonly class PostgresCacheRefresh implements SynchronousCacheRefresh
{
    private RefreshWakes $wakes;

    public function __construct(
        private Connection $connection,
        AsyncMessageSender $sender,
        string $route = RefreshWorker::class,
    ) {
        $this->wakes = new RefreshWakes($connection, $sender, $route);
    }

    /** Registering the same work again preserves its cursor and pending work. */
    public function activate(string $id, string $family, string $key, ?string $signature = null): bool
    {
        return $this->register($id, $family, $key, $signature, false);
    }

    private function register(string $id, string $family, string $key, ?string $signature, bool $offline): bool
    {
        return $this->connection->transactional(function () use ($id, $family, $key, $signature, $offline): bool {
            $this->lockRouting([$family]);
            $created = $this->connection->executeStatement(
                'INSERT INTO cache_refresh_work (id, family, work_key, signature, offline) VALUES (?, ?, ?, ?, CAST(? AS boolean) OR EXISTS (SELECT 1 FROM cache_refresh_work WHERE family = ? AND offline)) ON CONFLICT (id) DO NOTHING',
                [
                    $id,
                    $family,
                    $key,
                    $signature,
                    $offline ? 'true' : 'false',
                    $family,
                ],
            );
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

    /**
     * @param string|list<string> $families
     * @param ?list<string> $keys Limit routing locks to the requested keys when they are already known.
     * @return list<array{id: string, family: string, work_key: string, phase: string, signature: ?string}>
     */
    public function works(string|array $families, ?array $keys = null): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Resolve works inside the transaction that invalidates them.');
        }
        $sql = 'SELECT id FROM cache_refresh_work WHERE family IN (?)';
        $parameters = [(array) $families];
        $types = [ArrayParameterType::STRING];
        if (null !== $keys) {
            $sql .= ' AND work_key IN (?)';
            $parameters[] = $keys;
            $types[] = ArrayParameterType::STRING;
        }
        $ids = $this->connection->fetchFirstColumn($sql . ' ORDER BY id FOR KEY SHARE', $parameters, $types);
        if ([] === $ids) {
            return [];
        }
        // This distinct statement sees a cutover committed while the locks were being acquired.
        /** @var list<array{id: string, family: string, work_key: string, phase: string, signature: ?string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, family, work_key, phase, signature FROM cache_refresh_work WHERE id IN (?) ORDER BY id',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    public function routingWorks(string|array $families): array
    {
        $families = (array) $families;
        $this->lockRouting($families);
        // Take a fresh READ COMMITTED snapshot after any concurrent layout change commits.
        /** @var list<array{id: string, family: string, work_key: string, phase: string, signature: ?string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, family, work_key, phase, signature FROM cache_refresh_work WHERE family IN (?) ORDER BY id',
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
                "SELECT id, family, work_key, phase, offline, signature, encode(cursor, 'hex') AS cursor FROM cache_refresh_work
                 WHERE family = ? AND id IN (?) ORDER BY id FOR UPDATE",
                [$family, $ids],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
            if ([] === $rows || count($rows) !== count($ids)) {
                throw new \LogicException('Refresh topology changed.');
            }
            $cursors = [];
            foreach ($rows as $row) {
                if ('building' !== $row['phase'] || null !== $row['signature']) {
                    throw new \LogicException('Only asynchronous work can be replaced.');
                }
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
            foreach ($ids as $id) {
                $this->clearRequests($id);
            }
            $this->connection->executeStatement(
                'DELETE FROM cache_refresh_work WHERE id IN (?)',
                [$ids],
                [ArrayParameterType::STRING],
            );
            $targets = [];
            foreach ($new as $key => $cursor) {
                $id = bin2hex(random_bytes(16));
                $this->connection->executeStatement(
                    "INSERT INTO cache_refresh_work (id, family, work_key, cursor, offline) VALUES (?, ?, ?, decode(?, 'hex'), CAST(? AS boolean))",
                    [
                        $id,
                        $family,
                        (string) $key,
                        null === $cursor ? null : bin2hex($cursor),
                        $rows[0]['offline'] ? 'true' : 'false',
                    ],
                );
                $targets[] = ['work' => $id];
            }
            $this->invalidateInTransaction($targets);
        });
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets, bool $wake = true): void
    {
        if ([] === $targets) {
            return;
        }

        $this->connection->transactional(fn() => $this->invalidateInTransaction($targets, $wake));
    }

    public function invalidateInTransaction(array $targets, bool $wake = true): void
    {
        if ([] === $targets) {
            return;
        }
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Invalidating in the source transaction requires an active transaction.');
        }
        $sql = <<<'SQL'
            WITH targets AS (
                SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
            ), routed AS (
                SELECT id, phase, offline FROM cache_refresh_work WHERE id IN (SELECT work FROM targets)
                ORDER BY id FOR KEY SHARE
            ), rejected AS (
                SELECT id FROM routed WHERE phase = 'live'
            ), signals AS (
                INSERT INTO cache_refresh_request (work, tag)
                SELECT work, tag FROM targets WHERE NOT EXISTS (SELECT 1 FROM rejected)
                RETURNING work
            ), candidates AS (
                SELECT DISTINCT work, '-infinity'::timestamptz AS available_at FROM signals
                JOIN routed ON routed.id = signals.work WHERE NOT routed.offline AND CAST(? AS boolean)
            )
            SQL;
        $this->wakes->enqueue(
            $sql,
            [json_encode($targets, JSON_THROW_ON_ERROR), $wake ? 'true' : 'false'],
            checkPhase: true,
        );
    }

    /** @param list<string> $works Wake previously recorded work without adding invalidations. */
    public function wake(array $works): void
    {
        if ([] === $works) {
            return;
        }
        $this->connection->transactional(function () use ($works): void {
            $this->wakes->enqueue(
                <<<'SQL'
                    WITH candidates AS (
                        SELECT DISTINCT work, '-infinity'::timestamptz AS available_at
                        FROM (SELECT id AS work, offline FROM cache_refresh_work
                              WHERE id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
                              ORDER BY id FOR KEY SHARE) locked WHERE NOT offline
                    )
                    SQL,
                [json_encode($works, JSON_THROW_ON_ERROR)],
            );
        });
    }

    public function backfill(string $family, RefreshWorker $worker): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Backfill commits each page independently.');
        }
        $handler = $worker->handler($family);
        $ids = $this->connection->transactional(function () use ($family, $handler): array {
            $this->lockRouting([$family], true);
            /** @var list<array{id: string, offline: bool}> $rows */
            $rows = $this->connection->fetchAllAssociative('SELECT id, offline FROM cache_refresh_work WHERE family = ? ORDER BY id', [
                $family,
            ]);
            if ([] === $rows) {
                if (!$handler instanceof OfflineRefreshWork) {
                    throw new \LogicException(
                        'The refresh handler must declare its initial works for offline deployment.',
                    );
                }
                $ids = [];
                foreach ($handler->initialWorks() as $key => $id) {
                    $signature = $handler instanceof SignedRefreshWork ? $handler->signature((string) $key) : null;
                    $this->register($id, $family, (string) $key, $signature, true);
                    $ids[] = $id;
                }
                return $ids;
            }
            foreach ($rows as $row) {
                if (!$row['offline']) {
                    throw new \LogicException('This refresh family is already active.');
                }
            }
            // Resume an interrupted traversal, or look for newer source data after a completed pass.
            $this->connection->executeStatement('INSERT INTO cache_refresh_request (work)
                SELECT id FROM cache_refresh_work w WHERE family = ? AND NOT EXISTS (
                    SELECT 1 FROM cache_refresh_request r WHERE r.work = w.id AND r.tag IS NULL
                )', [$family]);
            return array_column($rows, 'id');
        });
        foreach ($ids as $id) {
            $worker->backfillWork($id);
        }
    }

    public function activateFamily(string $family): void
    {
        $this->connection->transactional(function () use ($family): void {
            $this->lockRouting([$family], true);
            // Fence producers holding KEY SHARE before enabling wakes.
            $ids = $this->connection->fetchFirstColumn('SELECT id FROM cache_refresh_work WHERE family = ? ORDER BY id FOR UPDATE', [
                $family,
            ]);
            if ([] === $ids) {
                throw new \LogicException('Backfill the family before activation.');
            }
            /** @var list<array{work: string}> $targets */
            $targets = $this->connection->fetchAllAssociative('UPDATE cache_refresh_work SET offline = false WHERE family = ? AND offline RETURNING id AS work', [
                $family,
            ]);
            $this->invalidateInTransaction($targets);
        });
    }

    public function refreshPage(string $id, RefreshWork $handler, ?string $signature = null): bool
    {
        return $this->rebuild($id, $handler, false, $signature);
    }

    public function goLive(string $id, RefreshWork $handler, ?string $signature = null): void
    {
        $this->rebuild($id, $handler, true, $signature);
    }

    private function rebuild(string $id, RefreshWork $handler, bool $activate, ?string $signature): bool
    {
        return $this->connection->transactional(function () use ($id, $handler, $activate, $signature): bool {
            // FOR UPDATE excludes both KEY SHARE source writers and NO KEY UPDATE workers.
            $lock = $activate ? 'FOR UPDATE' : 'FOR NO KEY UPDATE';
            $work = $this->connection->fetchAssociative("SELECT phase, offline, signature, work_key, encode(cursor, 'hex') AS cursor FROM cache_refresh_work WHERE id = ? "
            . $lock, [$id]);
            if (false === $work || $work['signature'] !== $signature) {
                throw new \LogicException('Unknown work or incompatible refresh definition.');
            }
            if ($work['offline']) {
                throw new \LogicException('Use the family backfill command for offline work.');
            }
            if ('live' === $work['phase']) {
                return false;
            }
            $cursor = null === $work['cursor'] ? null : pack('H*', (string) $work['cursor']);
            $continuing =
                false !== $this->connection->fetchOne('SELECT id FROM cache_refresh_request WHERE work = ? AND continuation', [
                    $id,
                ]);
            $repeat =
                $activate
                && $continuing
                && false !== $this->connection->fetchOne('SELECT id FROM cache_refresh_request WHERE work = ? AND tag IS NULL AND NOT continuation LIMIT 1', [
                    $id,
                ]);
            if (!$activate) {
                // Consume only the signals observed before loading the page. A new
                // whole-work signal during a continuation belongs to the following pass.
                $this->connection->executeStatement('DELETE FROM cache_refresh_request WHERE work = ? AND tag IS NULL AND continuation = CAST(? AS boolean)', [
                    $id,
                    $continuing ? 'true' : 'false',
                ]);
            }
            $progress = RefreshTraversal::run($handler, (string) $work['work_key'], $cursor, $activate, $repeat);
            $cursor = $progress->cursor;
            if ($activate) {
                // All source transactions holding KEY SHARE have now finished.
                // A fresh statement sees their requests, including delayed retries.
                while (
                    [] !== ($tags = $this->connection->fetchFirstColumn('SELECT DISTINCT tag FROM cache_refresh_request WHERE work = ? AND tag IS NOT NULL ORDER BY tag LIMIT 100', [
                        $id,
                    ]))
                ) {
                    /** @var non-empty-list<string> $tags */
                    $handler->refreshTags((string) $work['work_key'], $tags);
                    $this->connection->executeStatement(
                        'DELETE FROM cache_refresh_request WHERE work = ? AND tag IN (?)',
                        [$id, $tags],
                        [ParameterType::STRING, ArrayParameterType::STRING],
                    );
                }
                $this->clearRequests($id);
            } elseif ($progress->more) {
                $this->connection->insert('cache_refresh_request', ['work' => $id, 'continuation' => 'true']);
                $this->wake([$id]);
            }
            $this->connection->executeStatement("UPDATE cache_refresh_work SET cursor = decode(?, 'hex'), phase = ? WHERE id = ?", [
                null === $cursor ? null : bin2hex($cursor),
                $activate ? 'live' : 'building',
                $id,
            ]);
            return $progress->more;
        });
    }

    private function clearRequests(string $id): void
    {
        $this->connection->executeStatement('DELETE FROM cache_refresh_request WHERE work = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM cache_refresh_wake WHERE work = ?', [$id]);
    }

    /** @param array<string, RefreshWork> $families */
    public function worker(
        array $families,
        int $batchSize = 100,
        int $maxPagesPerWake = RefreshWorker::DEFAULT_PAGES_PER_WAKE,
    ): RefreshWorker {
        return new RefreshWorker($this->connection, $this->wakes, $families, $batchSize, $maxPagesPerWake);
    }
}
