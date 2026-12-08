<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\RefreshWork;

final readonly class PostgresCacheRefresh implements CacheRefresh
{
    public function __construct(
        private Connection $connection,
    ) {}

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
                $targets[] = ['work' => $id];
            }
            $this->invalidateInTransaction($targets);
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
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO cache_refresh_request (work, tag)
                SELECT DISTINCT work, tag FROM jsonb_to_recordset(CAST(? AS jsonb)) AS target(work text, tag text)
                ORDER BY work, tag
                SQL,
            [json_encode($targets, JSON_THROW_ON_ERROR)],
        );
    }

    /** @param array<string, RefreshWork> $families */
    public function worker(array $families, int $batchSize = 100): RefreshWorker
    {
        return new RefreshWorker($this->connection, $families, $batchSize);
    }
}
