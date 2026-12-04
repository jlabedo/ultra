<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\Transaction\TransactionMode;
use Ultra\UnitOfWork\DbalTransactionManager;

final readonly class PostgresCacheRefresh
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
    public function activate(string $id, string $family, string $key): void
    {
        $this->transactions->transactional(function () use ($id, $family, $key): void {
            $created = $this->connection->executeStatement('INSERT INTO cache_refresh_work (id, family, work_key) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING', [
                $id,
                $family,
                $key,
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
        }, TransactionMode::JoinOrStart);
    }

    /** @return list<array{id: string, work_key: string}> */
    public function works(string $family): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Resolve works inside the transaction that invalidates them.');
        }
        /** @var list<array{id: string, work_key: string}> */
        return $this->connection->fetchAllAssociative('SELECT id, work_key FROM cache_refresh_work WHERE family = ? ORDER BY id FOR KEY SHARE', [
            $family,
        ]);
    }

    /** @param list<array{work: string, tag?: ?string}> $targets */
    public function invalidate(array $targets, bool $wake = true): void
    {
        if ([] === $targets) {
            return;
        }

        $sql = <<<'SQL'
            WITH signals AS (
                INSERT INTO cache_refresh_request (work, tag)
                SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
                RETURNING work
            ), candidates AS (
                SELECT DISTINCT work, '-infinity'::timestamptz AS available_at FROM signals WHERE CAST(? AS boolean)
            )
            SQL;
        $this->transactions->transactional(function () use ($sql, $targets, $wake): void {
            $this->wakes->enqueue($sql, [json_encode($targets, JSON_THROW_ON_ERROR), $wake ? 'true' : 'false']);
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

    /** @param array<string, RefreshWork> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $this->wakes, $families, $batchSize);
    }
}
