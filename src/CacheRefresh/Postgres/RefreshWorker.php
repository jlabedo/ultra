<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\SignedRefreshWork;

final readonly class RefreshWorker
{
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
        private array $families,
        private int $batchSize = 100,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Batch size must be positive.');
        }
    }

    /** Process one eligible batch. False means no configured work is ready and unlocked. */
    public function processOne(?string $family = null): bool
    {
        if (null !== $family && !isset($this->families[$family])) {
            throw new \LogicException("Unknown refresh family: {$family}");
        }
        $families = null === $family ? array_keys($this->families) : [$family];
        if ([] === $families) {
            return false;
        }
        do {
            $outcome = $this->connection->transactional(fn(): RefreshBatchOutcome => $this->processBatch($families));
        } while (RefreshBatchOutcome::StaleSelection === $outcome);

        return RefreshBatchOutcome::Attempted === $outcome;
    }

    /** @return int Number of batches attempted, including failed batches deferred for retry. */
    public function drain(?string $family = null): int
    {
        $count = 0;
        while ($this->processOne($family)) {
            ++$count;
        }
        return $count;
    }

    /** @param non-empty-list<array-key> $families */
    private function processBatch(array $families): RefreshBatchOutcome
    {
        $work = $this->connection->fetchAssociative(
            "SELECT w.id, w.family, w.work_key, w.signature, encode(w.cursor, 'hex') AS cursor
            FROM cache_refresh_work w
            JOIN LATERAL (
                SELECT r.id FROM cache_refresh_request r
                WHERE r.work = w.id AND r.retry_at <= statement_timestamp() AND "
            . self::ELIGIBLE_SCOPE
            . "
                ORDER BY r.id LIMIT 1
            ) first ON true
            WHERE w.family IN (?) AND w.phase = 'building'
            ORDER BY first.id LIMIT 1 FOR NO KEY UPDATE OF w SKIP LOCKED",
            [$families],
            [ArrayParameterType::STRING],
        );
        if (false === $work) {
            return RefreshBatchOutcome::Idle;
        }

        $id = (string) $work['id'];
        $rows = $this->batch($id);
        if ([] === $rows) {
            // A previous worker may have consumed the selected request before we locked the work.
            return RefreshBatchOutcome::StaleSelection;
        }
        $handler = $this->checkedHandler($work);
        try {
            $this->connection->transactional(fn() => $this->applyBatch($id, $work, $rows, $handler));
        } catch (\Throwable $failure) {
            $this->connection->executeStatement(
                "UPDATE cache_refresh_request SET failures = failures + 1, last_error = ?,
                 retry_at = clock_timestamp() + interval '1 second' * power(2, least(8, failures))
                 WHERE id IN (?)",
                [str_replace("\0", '', $failure->getMessage()), array_column($rows, 'id')],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
        }
        return RefreshBatchOutcome::Attempted;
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
        $handler = $this->families[$work['family']];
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
    private function applyBatch(string $work, array $record, array $rows, RefreshWork $handler): void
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
            return;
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
    }
}
