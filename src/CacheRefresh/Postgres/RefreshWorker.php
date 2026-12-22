<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\CacheRefresh\InitialTraversal;
use Ultra\CacheRefresh\RefreshExecutor;
use Ultra\CacheRefresh\RefreshInstance;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\UnitOfWork\DbalUnitOfWork;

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

    /** Pending work tied to the receipt with a runnable request or a runnable traversal ahead of it. */
    private const string RECEIPT_WORKS = 'SELECT r.work FROM cache_refresh_request r
        WHERE r.receipts IS NOT NULL AND r.receipts @> CAST(? AS jsonb)
          AND r.retry_at <= statement_timestamp()
          AND (' . self::ELIGIBLE_SCOPE . ' OR (
              r.tag IS NULL AND NOT r.continuation AND EXISTS (
                  SELECT 1 FROM cache_refresh_request c WHERE c.work = r.work AND c.continuation
                    AND c.retry_at <= statement_timestamp()
              )
          ))';

    // Limit both probes to one instance, even when many sources are still building.
    private const string DEPENDENCIES_READY = <<<'SQL'
         AND (w.initial_traversal NOT IN ('new', 'pending') OR w.family NOT IN (
             SELECT d.consumer FROM jsonb_to_recordset(CAST(? AS jsonb)) AS d(consumer text, source text)
             WHERE (SELECT 1 FROM cache_refresh_work WHERE family = d.source LIMIT 1) IS NULL
                OR (SELECT 1 FROM cache_refresh_work WHERE family = d.source AND initial_traversal <> 'done' LIMIT 1) IS NOT NULL
         ))
        SQL;

    private Connection $connection;
    private ?string $dependencyFilter;

    /**
     * @param array<array-key, TargetedRefresh|Traversal> $families
     * @param array<array-key, list<string>> $dependencies
     */
    public function __construct(
        private DbalUnitOfWork $unitOfWork,
        private array $families,
        private PostgresCacheRefresh $cache,
        private int $batchSize = 100,
        private array $dependencies = [],
    ) {
        $this->connection = $unitOfWork->connection();
        $this->dependencyFilter = $this->dependenciesFor(array_keys($families));
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Batch size must be positive.');
        }
    }

    /** @param list<array-key> $families */
    private function dependenciesFor(array $families): ?string
    {
        $edges = [];
        foreach ($families as $family) {
            foreach ($this->dependencies[$family] ?? [] as $source) {
                $edges[] = ['consumer' => (string) $family, 'source' => $source];
            }
        }
        return [] === $edges ? null : json_encode($edges, JSON_THROW_ON_ERROR);
    }

    /** Opt in to running local batches while waiting on receipts. */
    public function tracking(): RefreshTracking
    {
        return $this->cache->tracking()->withProgress($this->processForReceipt(...));
    }

    /** @param non-empty-list<string> $families */
    private function processForReceipt(string $receipt, array $families, float $deadline): bool
    {
        $families = array_values(array_intersect($families, array_keys($this->families)));
        if ([] === $families || (hrtime(true) / 1_000_000) >= $deadline) {
            return false;
        }

        $receiptFilter = json_encode([$receipt], JSON_THROW_ON_ERROR);
        return RefreshBatchOutcome::Attempted === $this->connection->transactional(
            fn() => $this->processBatch($families, $receiptFilter, $deadline),
        );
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
    private function processBatch(
        array $families,
        ?string $receipt = null,
        ?float $deadline = null,
    ): RefreshBatchOutcome {
        if ($this->unitOfWork->isActive()) {
            throw new \LogicException('Drain cache refreshes outside application work.');
        }
        $parameters = [$families];
        $types = [ArrayParameterType::STRING];
        $dependencyCondition = '';
        if (null !== $this->dependencyFilter) {
            $filter = $families === array_keys($this->families)
                ? $this->dependencyFilter
                : $this->dependenciesFor($families);
            if (null !== $filter) {
                $dependencyCondition = self::DEPENDENCIES_READY;
                $parameters[] = $filter;
                $types[] = ParameterType::STRING;
            }
        }
        $receiptCondition = '';
        if (null !== $receipt) {
            $receiptCondition = ' AND w.id IN (' . self::RECEIPT_WORKS . ')';
            $parameters[] = $receipt;
            $types[] = ParameterType::STRING;
        }
        $selection =
            "SELECT first.id AS request_id, w.id, w.family, w.work_key, w.initial_traversal, encode(w.cursor, 'hex') AS cursor
            FROM cache_refresh_work w
            JOIN LATERAL (
                SELECT r.id FROM cache_refresh_request r
                WHERE r.work = w.id AND (r.tag IS NULL OR w.initial_traversal NOT IN ('pending', 'running'))
                  AND r.retry_at <= statement_timestamp() AND "
            . self::ELIGIBLE_SCOPE
            . '
                ORDER BY r.id LIMIT 1
            ) first ON true
            WHERE w.family IN (?)'
            . $dependencyCondition
            . $receiptCondition
            . ' ORDER BY first.id LIMIT 1 FOR NO KEY UPDATE OF w SKIP LOCKED';
        if (null === $receipt) {
            // Lock the work first, then recheck deletion and retry on the selected row.
            // A continuation forms its own batch even with other requests pending:
            // cache_refresh_continuation allows only one per work.
            $selection = 'WITH picked AS MATERIALIZED (' . $selection . ')
                SELECT p.*, single_request.id AS single_id, single_request.tag FROM picked p
                LEFT JOIN LATERAL (
                    SELECT r.id, r.tag FROM cache_refresh_request r
                    WHERE r.id = p.request_id AND r.retry_at <= statement_timestamp()
                      AND (r.continuation OR NOT EXISTS (
                          SELECT 1 FROM cache_refresh_request other
                          WHERE other.work = p.id AND other.id <> p.request_id
                      ))
                    FOR NO KEY UPDATE OF r
                ) single_request ON true';
        }
        $work = $this->connection->fetchAssociative($selection, $parameters, $types);
        if (false === $work) {
            return RefreshBatchOutcome::Idle;
        }

        $id = (string) $work['id'];
        $rows = isset($work['single_id'])
            ? [['id' => (string) $work['single_id'], 'tag' => null === $work['tag'] ? null : (string) $work['tag']]]
            : $this->batch($id, $receipt);
        if ([] === $rows) {
            // A previous worker may have consumed the selected request before we locked the work.
            return RefreshBatchOutcome::StaleSelection;
        }
        if (null !== $deadline && (hrtime(true) / 1_000_000) >= $deadline) {
            return RefreshBatchOutcome::Idle;
        }

        $handler = $this->families[$work['family']];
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
    private function batch(string $work, ?string $receipt): array
    {
        $parameters = [$work];
        $types = [ParameterType::STRING];
        $receiptCondition = '';
        if (null !== $receipt) {
            // Recheck the receipt in the snapshot taken after locking the work.
            $receiptCondition = ' AND r.work IN (' . self::RECEIPT_WORKS . ')';
            $parameters[] = $receipt;
            $types[] = ParameterType::STRING;
        }
        $parameters[] = $this->batchSize;
        $types[] = ParameterType::INTEGER;

        // Oldest eligible request chooses the batch kind. A failing input retries alone.
        $sql = 'WITH ready AS NOT MATERIALIZED (
            SELECT r.* FROM cache_refresh_request r JOIN cache_refresh_work w ON w.id = r.work
            WHERE r.work = ? AND (r.tag IS NULL OR w.initial_traversal NOT IN (\'pending\', \'running\'))
              AND r.retry_at <= statement_timestamp()
              AND ' . self::ELIGIBLE_SCOPE . $receiptCondition . '
        ), first AS (SELECT * FROM ready ORDER BY id LIMIT 1)
        SELECT r.id, r.tag FROM ready r CROSS JOIN first
        WHERE r.id = first.id OR (
            first.failures = 0 AND r.failures = 0 AND (r.tag IS NULL) = (first.tag IS NULL)
            AND r.continuation = first.continuation
        )
        ORDER BY r.id LIMIT ?';
        /** @var list<array{id: int|string, tag: ?string}> */
        return $this->connection->fetchAllAssociative($sql, $parameters, $types);
    }

    /** @param array<string,mixed> $record
     * @param non-empty-list<array{id: int|string, tag: ?string}> $rows
     */
    private function applyBatch(string $work, array $record, array $rows, TargetedRefresh|Traversal $handler): void
    {
        $executor = new RefreshExecutor(
            $this->cache,
            new RefreshInstance((string) $record['family'], (string) $record['work_key'], $work),
            $handler,
        );
        $cursor = null === $record['cursor'] ? null : pack('H*', (string) $record['cursor']);
        $initial = InitialTraversal::from((string) $record['initial_traversal']);
        $ids = array_column($rows, 'id');
        // Child requests precede the parent's follow-up traversal or continuation.
        $queue = $this->cache->pending();
        if (null !== $rows[0]['tag']) {
            /** @var non-empty-list<string> $tags */
            $tags = array_values(array_unique(array_column($rows, 'tag')));
            $schedule = $queue->isolated(fn() => $this->unitOfWork->runInTransaction(
                static fn() => $executor->refreshScopes($tags, $cursor),
            ));
            if (InitialTraversal::Unstarted === $initial && isset($this->dependencies[$record['family']])) {
                $this->connection->executeStatement("UPDATE cache_refresh_work SET initial_traversal = 'started' WHERE id = ?", [
                    $work,
                ]);
            }
            // Only tagged rows are consumed. They cannot affect the pending traversal check.
            $this->connection->executeStatement(
                'WITH consumed AS (DELETE FROM cache_refresh_request WHERE id IN (?))
                 INSERT INTO cache_refresh_request (work)
                 SELECT ? WHERE CAST(? AS boolean) AND NOT EXISTS (
                     SELECT 1 FROM cache_refresh_request WHERE work = ? AND tag IS NULL
                 )',
                [$ids, $work, $schedule, $work],
                [ArrayParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING],
            );
            return;
        }
        $progress = $queue->isolated(fn() => $this->unitOfWork->runInTransaction(
            static fn() => $executor->traverse($cursor),
        ));
        // Consume only the selected IDs. A successor continuation must follow deletion of its predecessor.
        $sql = $progress->more ? <<<'SQL'
                WITH consumed AS (
                    DELETE FROM cache_refresh_request WHERE id IN (?) RETURNING receipts
                ), advanced AS (
                    UPDATE cache_refresh_work SET cursor = decode(?, 'hex'),
                        initial_traversal = ?
                    WHERE id = ? RETURNING id
                )
                INSERT INTO cache_refresh_request (work, continuation, receipts)
                SELECT id, true, (
                    SELECT jsonb_agg(DISTINCT receipt)
                    FROM consumed CROSS JOIN LATERAL jsonb_array_elements_text(consumed.receipts) AS receipt
                ) FROM advanced
                WHERE EXISTS (SELECT 1 FROM consumed)
                SQL : <<<'SQL'
                WITH consumed AS (DELETE FROM cache_refresh_request WHERE id IN (?))
                UPDATE cache_refresh_work SET cursor = decode(?, 'hex'), initial_traversal = ? WHERE id = ?
                SQL;
        $this->connection->executeStatement(
            $sql,
            [
                $ids,
                null === $progress->cursor ? null : bin2hex($progress->cursor),
                ($progress->more ? $initial->start() : InitialTraversal::Completed)->value,
                $work,
            ],
            [ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }
}
