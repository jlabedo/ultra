<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;
use Ultra\Postgres\Rows;
use Ultra\Postgres\Session;

/** @internal Checks append conditions after the lock strategy has acquired its locks. */
final readonly class AppendConditionCheck
{
    private const int MAX_CONDITIONS = 256;
    private const int MAX_PARAMETERS = 65_535;

    /**
     * @param array<array-key, AppendCondition> $conditions
     * @param \Closure(Checkpoint): array{string, list<int|string>} $fromPredicate
     * @param \Closure(StreamQuery): array{string, list<int|string>} $queryPredicate
     */
    public static function assertSatisfied(
        Session $connection,
        string $table,
        array $conditions,
        \Closure $fromPredicate,
        \Closure $queryPredicate,
    ): void {
        $queries = [];
        $checks = [];
        $params = [];
        foreach ($conditions as $condition) {
            if ($condition->query->isEmpty()) {
                continue;
            }
            [$from, $fromParams] = $fromPredicate($condition->checkpoint);
            [$query, $queryParams] = $queryPredicate($condition->query);
            if (
                count($queries) === self::MAX_CONDITIONS
                || (count($params) + count($fromParams) + count($queryParams)) > self::MAX_PARAMETERS
            ) {
                self::checkBatch($connection, $queries, $checks, $params);
                $queries = [];
                $checks = [];
                $params = [];
            }

            $queries[] = $condition->query;
            $checks[] = sprintf(
                'WHEN EXISTS (SELECT 1 FROM %s e WHERE (%s) AND (%s)) THEN %d',
                $table,
                $from,
                $query,
                count($queries),
            );
            array_push($params, ...$fromParams, ...$queryParams);
        }
        self::checkBatch($connection, $queries, $checks, $params);
    }

    /**
     * @param list<StreamQuery> $queries
     * @param list<string> $checks
     * @param list<int|string> $params
     */
    private static function checkBatch(Session $connection, array $queries, array $checks, array $params): void
    {
        if ([] === $checks) {
            return;
        }

        // CASE evaluates conditions in order and returns the first stale query's position.
        $connection
            ->query('SELECT CASE ' . implode(' ', $checks) . ' ELSE 0 END', $params)
            ->then(static function (Rows $result) use ($queries, $connection): void {
                $conflict = (int) $result->fetchOne();
                if (0 !== $conflict) {
                    throw new ConcurrencyException($queries[$conflict - 1]->describe(), $connection->pipelineError);
                }
            });
    }
}
