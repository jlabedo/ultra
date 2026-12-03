<?php

declare(strict_types=1);

namespace Ultra\Coordination_Postgres\Tracking;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;

final readonly class PostgresDirtyKeyTracker implements DirtyKeyTracker
{
    public function __construct(
        private Connection $connection,
        private string $table = 'coordination_dirty_keys',
    ) {}

    public function bump(string $channel, string $key): void
    {
        $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %1$s (channel, key, counter) VALUES (?, ?, 1)
                 ON CONFLICT (channel, key)
                 DO UPDATE SET counter = %1$s.counter + 1, updated_at = statement_timestamp()',
                $this->table,
            ),
            [$channel, $key],
            [ParameterType::STRING, ParameterType::STRING],
        );
    }

    public function bumpMany(array $keys): void
    {
        if ([] === $keys) {
            return;
        }
        if (1 === count($keys)) {
            $this->bump($keys[0]['channel'], $keys[0]['key']);

            return;
        }

        // Acquire row locks in the same order across overlapping batches.
        $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %1$s (channel, key, counter)
                 SELECT DISTINCT channel, key, 1
                 FROM jsonb_to_recordset(CAST(? AS JSONB)) AS dirty(channel TEXT, key TEXT)
                 ORDER BY channel, key
                 ON CONFLICT (channel, key)
                 DO UPDATE SET counter = %1$s.counter + 1, updated_at = statement_timestamp()',
                $this->table,
            ),
            [json_encode($keys, JSON_THROW_ON_ERROR)],
            [ParameterType::STRING],
        );
    }

    public function pending(int $limit = 256): array
    {
        $rows = $this->connection
            ->executeQuery(sprintf('SELECT channel, key, counter FROM %s
                 WHERE counter > 0
                 ORDER BY counter DESC, channel ASC, key ASC
                 LIMIT ?', $this->table), [$limit], [ParameterType::INTEGER])
            ->fetchAllAssociative();

        return $this->hydrate($rows);
    }

    public function pendingChannels(?string $after = null, int $limit = 256): array
    {
        if ($limit < 1) {
            return [];
        }

        $sql = sprintf('SELECT DISTINCT channel FROM %s WHERE counter > 0', $this->table);
        $params = [];
        $types = [];
        if (null !== $after) {
            $sql .= ' AND channel > ?';
            $params[] = $after;
            $types[] = ParameterType::STRING;
        }
        $params[] = $limit;
        $types[] = ParameterType::INTEGER;

        return array_map(
            static fn(mixed $channel): string => (string) $channel,
            $this->connection->fetchFirstColumn($sql . ' ORDER BY channel LIMIT ?', $params, $types),
        );
    }

    public function pendingForChannel(string $channel, int $limit = 256): array
    {
        $rows = $this->connection
            ->executeQuery(
                sprintf('SELECT channel, key, counter FROM %s
                 WHERE channel = ? AND counter > 0
                 ORDER BY counter DESC, key ASC
                 LIMIT ?', $this->table),
                [$channel, $limit],
                [ParameterType::STRING, ParameterType::INTEGER],
            )
            ->fetchAllAssociative();

        return $this->hydrate($rows);
    }

    public function drainSeen(string $channel, array $seen): int
    {
        $statement = $this->drainSeenStatement($channel, $seen);

        return null === $statement ? 0 : (int) $this->connection->executeStatement(...$statement);
    }

    /** @internal For composing writes with another PostgreSQL repository. */
    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /**
     * @internal For composing writes with another PostgreSQL repository.
     * @param array<array-key, int> $seen
     * @return array{string, list<string|int>, list<ParameterType>}|null
     */
    public function drainSeenStatement(string $channel, array $seen): ?array
    {
        $seen = array_filter($seen, static fn(int $counter): bool => $counter > 0);
        if ([] === $seen) {
            return null;
        }

        $values = [];
        $params = [];
        $types = [];
        foreach ($seen as $key => $counter) {
            $values[] = '(CAST(? AS TEXT), CAST(? AS BIGINT))';
            $params[] = (string) $key;
            $params[] = $counter;
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::INTEGER;
        }

        $params[] = $channel;
        $types[] = ParameterType::STRING;

        return [
            sprintf(
                'UPDATE %1$s AS dirty
                 SET counter = GREATEST(dirty.counter - seen.seen_counter, 0),
                     updated_at = statement_timestamp()
                 FROM (VALUES %2$s) AS seen(key, seen_counter)
                 WHERE dirty.channel = ? AND dirty.key = seen.key AND dirty.counter > 0',
                $this->table,
                implode(', ', $values),
            ),
            $params,
            $types,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<PendingKey>
     */
    private function hydrate(array $rows): array
    {
        return array_map(
            static fn(array $row): PendingKey => new PendingKey(
                (string) $row['channel'],
                (string) $row['key'],
                (int) $row['counter'],
            ),
            $rows,
        );
    }
}
