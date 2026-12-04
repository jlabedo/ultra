<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\RefreshTraversal;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\SynchronousCacheRefresh;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\Transaction\TransactionMode;
use Ultra\UnitOfWork\DbalTransactionManager;

final readonly class PostgresCacheRefresh implements SynchronousCacheRefresh
{
    private RefreshWakes $wakes;
    private DbalTransactionManager $transactions;

    public function __construct(
        private Connection $connection,
        AsyncMessageSender $sender,
        string $route = RefreshWorker::class,
    ) {
        $this->wakes = new RefreshWakes($connection, $sender, $route);
        $this->transactions = new DbalTransactionManager($connection);
    }

    /** Registering the same work again preserves its cursor and pending work. */
    public function activate(string $id, string $family, string $key, ?string $signature = null): bool
    {
        return $this->transactions->transactional(function () use ($id, $family, $key, $signature): bool {
            $created = $this->connection->executeStatement('INSERT INTO cache_refresh_work (id, family, work_key, signature) VALUES (?, ?, ?, ?) ON CONFLICT (id) DO NOTHING', [
                $id,
                $family,
                $key,
                $signature,
            ]);
            if (1 === $created) {
                $this->invalidate([['work' => $id]]);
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
        }, TransactionMode::JoinOrStart);
    }

    /**
     * @param ?list<string> $keys Limit routing locks to the requested keys when they are already known.
     * @return list<array{id: string, work_key: string, phase: string, signature: ?string}>
     */
    public function works(string $family, ?array $keys = null): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Resolve works inside the transaction that invalidates them.');
        }
        $sql = "SELECT id, current_setting('transaction_isolation') AS isolation FROM cache_refresh_work WHERE family = ?";
        $parameters = [$family];
        $types = [ParameterType::STRING];
        if (null !== $keys) {
            $sql .= ' AND work_key IN (?)';
            $parameters[] = $keys;
            $types[] = ArrayParameterType::STRING;
        }
        $locked = $this->connection->fetchAllAssociative($sql . ' ORDER BY id FOR KEY SHARE', $parameters, $types);
        if ([] === $locked) {
            return [];
        }
        if ('read committed' !== $locked[0]['isolation']) {
            throw new \LogicException('Routing refresh work requires READ COMMITTED isolation.');
        }
        // This distinct statement sees a cutover committed while the locks were being acquired.
        /** @var list<array{id: string, work_key: string, phase: string, signature: ?string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, work_key, phase, signature FROM cache_refresh_work WHERE id IN (?) ORDER BY id',
            [array_column($locked, 'id')],
            [ArrayParameterType::STRING],
        );
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets, bool $wake = true): void
    {
        if ([] === $targets) {
            return;
        }

        $sql = <<<'SQL'
            WITH targets AS (
                SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
            ), routed AS (
                SELECT id, phase FROM cache_refresh_work WHERE id IN (SELECT work FROM targets)
                ORDER BY id FOR KEY SHARE
            ), rejected AS (
                SELECT id FROM routed WHERE phase = 'live'
            ), signals AS (
                INSERT INTO cache_refresh_request (work, tag)
                SELECT work, tag FROM targets WHERE NOT EXISTS (SELECT 1 FROM rejected)
                RETURNING work
            ), candidates AS (
                SELECT DISTINCT work, '-infinity'::timestamptz AS available_at FROM signals WHERE CAST(? AS boolean)
            )
            SQL;
        $this->transactions->transactional(function () use ($sql, $targets, $wake): void {
            $this->wakes->enqueue(
                $sql,
                [json_encode($targets, JSON_THROW_ON_ERROR), $wake ? 'true' : 'false'],
                checkPhase: true,
            );
        }, TransactionMode::JoinOrStart);
    }

    /** @param list<string> $works Wake previously recorded work without adding invalidations. */
    public function wake(array $works): void
    {
        if ([] === $works) {
            return;
        }
        $this->transactions->transactional(function () use ($works): void {
            $this->wakes->enqueue(
                <<<'SQL'
                    WITH candidates AS (
                        SELECT DISTINCT work, '-infinity'::timestamptz AS available_at
                        FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS targets(work)
                    )
                    SQL,
                [json_encode($works, JSON_THROW_ON_ERROR)],
            );
        }, TransactionMode::JoinOrStart);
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
        return $this->transactions->transactional(
            function () use ($id, $handler, $activate, $signature): bool {
                // FOR UPDATE excludes both KEY SHARE source writers and NO KEY UPDATE workers.
                $lock = $activate ? 'FOR UPDATE' : 'FOR NO KEY UPDATE';
                $work = $this->connection->fetchAssociative("SELECT phase, signature, work_key, encode(cursor, 'hex') AS cursor FROM cache_refresh_work WHERE id = ? "
                . $lock, [$id]);
                if (false === $work || $work['signature'] !== $signature) {
                    throw new \LogicException('Unknown work or incompatible refresh definition.');
                }
                if ('live' === $work['phase']) {
                    return false;
                }
                $cursor = null === $work['cursor'] ? null : pack('H*', (string) $work['cursor']);
                if ('read committed' !== $this->connection->fetchOne('SHOW transaction_isolation')) {
                    throw new \LogicException('Refresh reconstruction requires READ COMMITTED isolation.');
                }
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
            },
            TransactionMode::JoinOrStart,
        );
    }

    private function clearRequests(string $id): void
    {
        $this->connection->executeStatement('DELETE FROM cache_refresh_request WHERE work = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM cache_refresh_wake WHERE work = ?', [$id]);
    }

    /** @param array<string, RefreshWork> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $this->wakes, $families, $batchSize);
    }
}
