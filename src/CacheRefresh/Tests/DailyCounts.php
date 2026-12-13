<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Tests;

use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;

/** Materialize one (user, day) per traversal batch, or many exact tags at once. */
final class DailyCounts implements RefreshWork
{
    public ?\Closure $afterRead = null;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function traverse(TraversalContext $pass): TraversalResult
    {
        [$user, $day] = null === $pass->cursor ? [null, null] : explode("\0", $pass->cursor);
        $row = $this->connection->fetchAssociative(<<<'SQL'
            INSERT INTO daily_total
            SELECT username, day, count(*) FROM action
            WHERE CAST(? AS text) IS NULL OR (username, day) > (?, CAST(? AS date))
            GROUP BY username, day ORDER BY username, day LIMIT 1
            ON CONFLICT (username, day) DO UPDATE SET total = excluded.total
            RETURNING username, day
            SQL, [$user, $user, $day]);
        if (null !== $this->afterRead) {
            ($this->afterRead)();
        }
        return false === $row
            ? new TraversalResult(null, false)
            : new TraversalResult($row['username'] . "\0" . $row['day'], true);
    }

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO daily_total
                SELECT t.username, t.day, count(a.username)
                FROM jsonb_to_recordset(CAST(? AS jsonb)) AS t(username text, day date)
                LEFT JOIN action a USING (username, day)
                GROUP BY t.username, t.day
                ON CONFLICT (username, day) DO UPDATE SET total = excluded.total
                SQL,
            [json_encode(array_map(static fn(string $tag): array => json_decode(
                $tag,
                true,
                flags: JSON_THROW_ON_ERROR,
            ), $batch->identifiers()), JSON_THROW_ON_ERROR)],
        );
        if (null !== $this->afterRead) {
            ($this->afterRead)();
        }
        return new ScopeResult();
    }
}
