<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\RefreshWake;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\SignedRefreshWork;
use Ultra\MessageHandling\Handler\MessageHandlerInterface;
use Ultra\MessageHandling\MessageContext;

final readonly class RefreshWorker implements MessageHandlerInterface
{
    public const int DEFAULT_PAGES_PER_WAKE = 8;

    /** A second whole-work signal waits for the current traversal to end.
     * New invalidations of a failed scope respect its outstanding retry.
     */
    private const string ELIGIBLE_SCOPE = <<<'SQL'
        (r.tag IS NOT NULL OR r.continuation OR NOT EXISTS (
            SELECT 1 FROM cache_refresh_request c WHERE c.work = r.work AND c.continuation
        )) AND (r.failures > 0 OR NOT EXISTS (
            SELECT 1 FROM cache_refresh_request f
            WHERE f.work = r.work AND f.failures > 0 AND f.continuation = r.continuation
              AND f.tag IS NOT DISTINCT FROM r.tag
        ))
        SQL;

    /** @param array<string, RefreshWork> $families */
    public function __construct(
        private Connection $connection,
        private RefreshWakes $wakes,
        private array $families,
        private int $batchSize = 100,
        private int $maxPagesPerWake = self::DEFAULT_PAGES_PER_WAKE,
    ) {
        if ($batchSize < 1 || $maxPagesPerWake < 1) {
            throw new \InvalidArgumentException('Batch size and page budget must be positive.');
        }
    }

    public function __invoke(object $message, MessageContext $context): null
    {
        if (!$message instanceof RefreshWake) {
            throw new \InvalidArgumentException('Expected a cache refresh wake.');
        }
        // A caller-owned transaction has no independent commit boundary between pages.
        $budget = $this->connection->isTransactionActive() ? 1 : $this->maxPagesPerWake;
        for ($page = 1; $page <= $budget; ++$page) {
            if (!$this->connection->transactional(fn(): bool => $this->processPage($message, $page < $budget))) {
                break;
            }
        }
        return null;
    }

    public function handler(string $family): RefreshWork
    {
        return $this->families[$family] ?? throw new \LogicException("Unknown refresh family: {$family}");
    }

    /** @internal Each page owns its transaction, including handler writes and progress. */
    public function backfillWork(string $id): void
    {
        do {
            $processed = $this->connection->transactional(function () use ($id): bool {
                $work = $this->connection->fetchAssociative(
                    "SELECT family, work_key, signature, encode(cursor, 'hex') AS cursor
                    FROM cache_refresh_work WHERE id = ? AND offline FOR NO KEY UPDATE",
                    [$id],
                );
                if (false === $work || [] === ($rows = $this->batch($id))) {
                    return false;
                }
                $this->applyBatch($id, $work, $rows, $this->checkedHandler($work));
                return true;
            });
        } while ($processed);
    }

    private function processPage(RefreshWake $wake, bool $canContinue): bool
    {
        $work = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT family, work_key, phase, signature, encode(cursor, 'hex') AS cursor
                FROM cache_refresh_work w
                JOIN cache_refresh_wake wake ON wake.work = w.id
                WHERE w.id = ? AND wake.id = ?
                FOR NO KEY UPDATE OF w FOR KEY SHARE OF wake
                SQL,
            [$wake->work, $wake->id],
        );
        if (false === $work) {
            return false;
        }

        $rows = 'building' === $work['phase'] ? $this->batch($wake->work) : [];
        if ([] !== $rows) {
            $handler = $this->checkedHandler($work);
            try {
                $more = $this->connection->transactional(fn(): bool => $this->applyBatch(
                    $wake->work,
                    $work,
                    $rows,
                    $handler,
                ));
            } catch (\Throwable $failure) {
                $this->connection->executeStatement(
                    "UPDATE cache_refresh_request SET failures = failures + 1, last_error = ?,
                     retry_at = clock_timestamp() + interval '1 second' * power(2, least(8, failures))
                     WHERE id IN (?)",
                    [str_replace("\0", '', $failure->getMessage()), array_column($rows, 'id')],
                    [ParameterType::STRING, ArrayParameterType::STRING],
                );
                $more = false;
            }
            if ($more && $canContinue) {
                return true;
            }
        }

        // Wait for producers sharing this wake before taking the next statement's snapshot.
        $this->connection->executeStatement('DELETE FROM cache_refresh_wake WHERE id = ?', [$wake->id]);
        $candidates = 'WITH candidates AS (
            SELECT r.work, min(r.retry_at) AS available_at FROM cache_refresh_request r
            WHERE r.work = ? AND ' . self::ELIGIBLE_SCOPE . ' GROUP BY r.work
        )';
        $this->wakes->enqueue($candidates, [$wake->work]);
        return false;
    }

    /** @return list<array{id: int|string, tag: ?string}> */
    private function batch(string $work): array
    {
        // Oldest eligible request chooses the batch kind. A failing input retries alone.
        $sql = 'WITH ready AS NOT MATERIALIZED (
            SELECT r.* FROM cache_refresh_request r WHERE r.work = ? AND r.retry_at <= statement_timestamp()
              AND ' . self::ELIGIBLE_SCOPE . '
        ), first AS (SELECT * FROM ready ORDER BY id LIMIT 1)
        SELECT r.id, r.tag FROM ready r CROSS JOIN first
        WHERE r.id = first.id OR (
            first.failures = 0 AND r.failures = 0 AND (r.tag IS NULL) = (first.tag IS NULL)
            AND r.continuation = first.continuation
        )
        ORDER BY r.id LIMIT ?';
        /** @var list<array{id: int|string, tag: ?string}> */
        return $this->connection->fetchAllAssociative(
            $sql,
            [$work, $this->batchSize],
            [
                ParameterType::STRING,
                ParameterType::INTEGER,
            ],
        );
    }

    /** @param array<string,mixed> $work */
    private function checkedHandler(array $work): RefreshWork
    {
        $handler = $this->handler((string) $work['family']);
        if (
            $handler instanceof SignedRefreshWork
            && $handler->signature((string) $work['work_key']) !== $work['signature']
        ) {
            throw new \LogicException('Worker has an incompatible refresh definition.');
        }
        return $handler;
    }

    /** @param array<string,mixed> $record
     * @param non-empty-list<array{id: int|string, tag: ?string}> $rows
     */
    private function applyBatch(string $work, array $record, array $rows, RefreshWork $handler): bool
    {
        $key = (string) $record['work_key'];
        $cursor = null === $record['cursor'] ? null : pack('H*', (string) $record['cursor']);
        $ids = array_column($rows, 'id');
        if (null !== $rows[0]['tag']) {
            $this->connection->executeStatement(
                'DELETE FROM cache_refresh_request WHERE id IN (?)',
                [$ids],
                [ArrayParameterType::STRING],
            );
            /** @var non-empty-list<string> $tags */
            $tags = array_values(array_unique(array_column($rows, 'tag')));
            $handler->refreshTags($key, $tags);
            return false;
        }
        $progress = $handler->refresh($key, $cursor);
        // Consume only the selected IDs. A successor continuation must follow deletion of its predecessor.
        $this->connection->executeStatement(<<<'SQL'
            WITH consumed AS (
                DELETE FROM cache_refresh_request WHERE id IN (?) RETURNING work
            ), advanced AS (
                UPDATE cache_refresh_work SET cursor = decode(?, 'hex')
                WHERE id = ? RETURNING id
            )
            INSERT INTO cache_refresh_request (work, continuation)
            SELECT id, true FROM advanced
            WHERE CAST(? AS boolean) AND EXISTS (SELECT 1 FROM consumed)
            SQL, [
            $ids,
            null === $progress->cursor ? null : bin2hex($progress->cursor),
            $work,
            $progress->more,
        ], [ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN]);
        return $progress->more;
    }
}
