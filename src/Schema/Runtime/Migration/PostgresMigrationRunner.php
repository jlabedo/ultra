<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

use Ultra\Dbal\Connection;
use Ultra\Dbal\Sql;

/**
 * @internal
 * @phpstan-type Migration array{id: string, snapshotHash: ?string, sql: ?string, sqlHash: ?string}
 */
final readonly class PostgresMigrationRunner
{
    private MigrationHistory $history;
    private string $journal;

    public function __construct(
        private Connection $connection,
        string $directory,
        string $metadataTable,
    ) {
        $this->history = new MigrationHistory($directory);
        $parts = explode('.', $metadataTable);
        if (1 === count($parts)) {
            array_unshift($parts, 'public');
        }
        if (
            2 !== count($parts)
            || !array_all(
                $parts,
                static fn(string $part): bool => 1 === preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $part),
            )
        ) {
            throw new \InvalidArgumentException(
                'The migration metadata table must be a lowercase PostgreSQL table name, optionally schema-qualified.',
            );
        }
        $this->journal = implode('.', array_map(Sql::identifier(...), $parts));
    }

    /** @return list<array{id: string, status: string, executedAt: ?string}> */
    public function status(): array
    {
        $migrations = $this->history->migrations();
        $applied = $this->verifiedJournal($migrations);
        $status = [];
        foreach ($migrations as $index => $migration) {
            $status[] = [
                'id' => $migration['id'],
                'status' => match (true) {
                    isset($applied[$index]) => 'Applied',
                    null === $migration['sql'] => 'Baseline required',
                    default => 'Pending',
                },
                'executedAt' => $applied[$index] ?? null,
            ];
        }

        return $status;
    }

    /** @return list<string> */
    public function migrate(): array
    {
        return $this->locked(function (): array {
            $migrations = $this->history->migrations();
            $journal = $this->verifiedJournal($migrations);
            $pending = array_slice($migrations, count($journal ?? []));
            if ([] !== $pending && null === $pending[0]['sql']) {
                throw new \LogicException(
                    'Record 000000-baseline with ultra:schema:baseline before applying migrations.',
                );
            }

            $applied = [];
            foreach ($pending as $index => $migration) {
                try {
                    $this->apply($migration, createJournal: null === $journal && 0 === $index);
                } catch (\Throwable $exception) {
                    throw new \RuntimeException(
                        sprintf('Migration "%s" failed: %s', $migration['id'], $exception->getMessage()),
                        previous: $exception,
                    );
                }
                $applied[] = $migration['id'];
            }

            return $applied;
        });
    }

    public function baseline(): bool
    {
        return $this->locked(function (): bool {
            $migrations = $this->history->migrations();
            $baseline = $migrations[0] ?? null;
            if (null === $baseline || null !== $baseline['sql']) {
                throw new \LogicException('The migration history has no 000000-baseline entry.');
            }
            $journal = $this->verifiedJournal($migrations);
            if (null !== $journal && [] !== $journal) {
                return false;
            }

            $this->apply($baseline, createJournal: null === $journal);

            return true;
        });
    }

    public function adopt(string $id): void
    {
        $this->locked(function () use ($id): void {
            $migrations = $this->history->migrations();
            $initial = $migrations[0] ?? null;
            if (null === $initial || null === $initial['sql']) {
                throw new \LogicException('Adoption requires a history starting with a SQL migration.');
            }
            if ($id !== $initial['id']) {
                throw new \LogicException(sprintf('Only the first migration "%s" can be adopted.', $initial['id']));
            }
            $journal = $this->verifiedJournal($migrations);
            if (null !== $journal && [] !== $journal) {
                throw new \LogicException('Adoption requires an empty migration journal.');
            }

            $this->apply($initial, createJournal: null === $journal, executeSql: false);
        });
    }

    /**
     * @param list<Migration> $migrations
     * @return list<string>|null Applied timestamps in history order, or null if the journal does not exist.
     */
    private function verifiedJournal(array $migrations): ?array
    {
        if (
            false === $this->connection->query('SELECT 1 WHERE to_regclass(?) IS NOT NULL', [
                $this->journal,
            ])->await()->fetchOne()
        ) {
            return null;
        }

        $executed = [];
        $rows = $this->connection
            ->query(sprintf(
                'SELECT id, snapshot_sha256, sql_sha256, executed_at::text AS executed_at FROM %s ORDER BY id COLLATE "C"',
                $this->journal,
            ))
            ->await()
            ->fetchAllAssociative();
        foreach ($rows as $index => $row) {
            $migration = $migrations[$index] ?? null;
            if (null === $migration || $migration['id'] !== $row['id']) {
                throw new \UnexpectedValueException(sprintf(
                    'Applied migration "%s" does not match the versioned history at position %d (expected "%s").',
                    (string) $row['id'],
                    $index + 1,
                    $migration['id'] ?? '(none)',
                ));
            }
            if (
                $migration['snapshotHash'] !== $row['snapshot_sha256']
                || $migration['sqlHash'] !== $row['sql_sha256']
            ) {
                throw new \UnexpectedValueException(sprintf(
                    'Applied migration "%s" has been modified.',
                    $migration['id'],
                ));
            }
            $executed[] = (string) $row['executed_at'];
        }

        return $executed;
    }

    /** @param Migration $migration */
    private function apply(array $migration, bool $createJournal, bool $executeSql = true): void
    {
        $write = function () use ($migration, $createJournal, $executeSql): void {
            if ($createJournal) {
                $this->connection->execute(<<<SQL
                    CREATE TABLE {$this->journal} (
                        id text PRIMARY KEY,
                        snapshot_sha256 text,
                        sql_sha256 text,
                        executed_at timestamptz NOT NULL DEFAULT clock_timestamp()
                    )
                    SQL);
                $this->connection->execute("COMMENT ON TABLE {$this->journal} IS 'managed-by:ultra'");
            }
            if ($executeSql && null !== $migration['sql']) {
                $this->connection->execute(self::transactionalScript($migration['sql']));
            }
            $this->connection->execute(
                "INSERT INTO {$this->journal} (id, snapshot_sha256, sql_sha256) VALUES (?, ?, ?)",
                [$migration['id'], $migration['snapshotHash'], $migration['sqlHash']],
            );
        };

        // Finish and commit this entry before submitting any part of the next one.
        $this->connection->transactions()->transactional(fn() => $this->connection->pipeline($write));
    }

    private static function transactionalScript(string $sql): string
    {
        // PostgreSQL rejects transaction control inside a PL/pgSQL EXECUTE.
        $tag = 'ultra_script';
        while (str_contains($sql, '$' . $tag . '$')) {
            $tag .= '_';
        }
        $script = '$' . $tag . '$';
        $tag = 'ultra_migration';
        while (str_contains($sql, '$' . $tag . '$')) {
            $tag .= '_';
        }
        $block = '$' . $tag . '$';

        return 'DO ' . $block . ' BEGIN EXECUTE ' . $script . $sql . $script . '; END; ' . $block;
    }

    /** @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function locked(\Closure $operation): mixed
    {
        if ($this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Schema migrations require a connection outside a transaction.');
        }

        $key = 'ultra.schema.migrations:' . $this->journal;
        $this->connection->query('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);
        try {
            return $operation();
        } finally {
            $this->connection->query('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }
    }
}
