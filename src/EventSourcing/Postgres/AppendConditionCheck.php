<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\StreamQuery;

/** @internal Checks append conditions after the lock strategy has acquired its locks. */
final readonly class AppendConditionCheck
{
    private const int MAX_CONDITIONS = 256;
    private const int MAX_PARAMETERS = 65_535;

    /**
     * @param array<array-key, AppendCondition> $conditions
     * @param \Closure(Checkpoint): array{string, list<int|string>, list<ParameterType>} $fromPredicate
     * @param \Closure(StreamQuery): array{string, list<int|string>, list<ParameterType>} $queryPredicate
     */
    public static function assertSatisfied(
        Connection $connection,
        string $table,
        array $conditions,
        \Closure $fromPredicate,
        \Closure $queryPredicate,
    ): void {
        $queries = [];
        $checks = [];
        $params = [];
        $types = [];
        foreach ($conditions as $condition) {
            if ($condition->query->isEmpty()) {
                continue;
            }
            [$from, $fromParams, $fromTypes] = $fromPredicate($condition->checkpoint);
            [$query, $queryParams, $queryTypes] = $queryPredicate($condition->query);
            if (
                count($queries) === self::MAX_CONDITIONS
                || (count($params) + count($fromParams) + count($queryParams)) > self::MAX_PARAMETERS
            ) {
                self::checkBatch($connection, $queries, $checks, $params, $types);
                $queries = [];
                $checks = [];
                $params = [];
                $types = [];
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
            array_push($types, ...$fromTypes, ...$queryTypes);
        }
        self::checkBatch($connection, $queries, $checks, $params, $types);
    }

    /**
     * @param list<StreamQuery> $queries
     * @param list<string> $checks
     * @param list<int|string> $params
     * @param list<ParameterType> $types
     */
    private static function checkBatch(
        Connection $connection,
        array $queries,
        array $checks,
        array $params,
        array $types,
    ): void {
        if ([] === $checks) {
            return;
        }

        // CASE evaluates conditions in order and returns the first stale query's position.
        $conflict = (int) $connection->fetchOne(
            'SELECT CASE ' . implode(' ', $checks) . ' ELSE 0 END',
            $params,
            $types,
        );
        if (0 !== $conflict) {
            throw new ConcurrencyException($queries[$conflict - 1]->describe());
        }
    }
}
