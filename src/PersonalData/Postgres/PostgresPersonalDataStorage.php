<?php

declare(strict_types=1);

namespace Ultra\PersonalData_Postgres;

use Ultra\Dbal\Connection;
use Ultra\PersonalData\CopyTable;
use Ultra\PersonalData\PersonalDataStorage;
use Ultra\PersonalData\SubjectErased;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** @phpstan-import-type Erasures from PersonalDataStorage */
final readonly class PostgresPersonalDataStorage implements PersonalDataStorage
{
    private const string DEFAULT_PREFIX = 'personal_data_';

    /** @param list<CopyTable> $copies */
    public function __construct(
        private Connection $connection,
        private string $tablePrefix = self::DEFAULT_PREFIX,
        private array $copies = [],
    ) {
        self::validatePrefix($tablePrefix);
    }

    private static function validatePrefix(string $prefix): void
    {
        if (1 !== preg_match('/^[a-z_][a-z0-9_]{0,42}$/D', $prefix)) {
            throw new \InvalidArgumentException('Use a lowercase, unqualified personal data table prefix.');
        }
    }

    /** @param list<TextIndex> $indexes */
    public static function schema(string $tablePrefix = self::DEFAULT_PREFIX, array $indexes = []): SchemaDefinition
    {
        self::validatePrefix($tablePrefix);
        $table = $tablePrefix . 'records';
        $definitions = [];
        foreach ($indexes as $index) {
            $id = 'idx_' . substr(hash('sha256', $index->expression), 0, 16);
            $name = $tablePrefix . $id;
            $definitions[] = new IndexDefinition(
                $id,
                $name,
                rawSql: "CREATE INDEX IF NOT EXISTS {$name} ON {$table} ({$index->expression})",
            );
        }

        return new SchemaDefinition([
            new TableDefinition(
                'personal_data.subjects',
                $tablePrefix . 'subjects',
                columns: [
                    new ColumnDefinition('subject', type: ColumnType::Text),
                    new ColumnDefinition('erased', type: ColumnType::Jsonb, nullable: true),
                ],
                primaryKey: ['subject'],
            ),
            new TableDefinition(
                'personal_data.records',
                $table,
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Uuid),
                    new ColumnDefinition('subject', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('category', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('value_type', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('payload', type: ColumnType::Jsonb, nullable: true),
                ],
                indexes: [
                    new IndexDefinition(
                        'subject',
                        $tablePrefix . 'records_subject_idx',
                        columns: ['subject', 'category'],
                        predicate: 'subject IS NOT NULL',
                    ),
                    ...$definitions,
                ],
                primaryKey: ['id'],
                checks: [
                    'erased_record' => '(subject IS NULL) = (payload IS NULL) AND (category IS NULL) = (payload IS NULL)',
                    'erased_type' => 'subject IS NOT NULL OR value_type IS NULL',
                ],
            ),
        ]);
    }

    /**
     * @param list<TextIndex> $indexes
     * @return list<string>
     */
    public static function createStatements(string $tablePrefix = self::DEFAULT_PREFIX, array $indexes = []): array
    {
        $generator = new PostgresSqlGenerator();
        $statements = [];
        foreach (self::schema($tablePrefix, $indexes)->tables as $table) {
            $statements[] = $generator->createTableIfNotExists($table, $table->name);
            foreach ($table->indexes as $index) {
                $statements[] = $index->rawSql ?? $generator->createIndexIfNotExists($index, $table->name);
            }
        }

        return $statements;
    }

    /** SQL subquery for IN (...). Bind one search value and restrict the owning rows in the outer query. */
    public function matchingReferences(TextIndex $index): string
    {
        return "SELECT id FROM {$this->tablePrefix}records WHERE {$index->expression} = {$index->parameter}";
    }

    public function load(array $ids, bool $forCopy = false): array
    {
        if ($forCopy && ([] === $this->copies || !$this->connection->transactions()->isTransactionActive())) {
            throw new \LogicException('Copying personal data requires declared copies and an active transaction.');
        }
        $lock = $forCopy ? ' ORDER BY id FOR SHARE' : '';
        $rows = $this->connection
            ->query(
                "SELECT id, subject, category, value_type, payload FROM {$this->tablePrefix}records WHERE id IN (SELECT json_array_elements_text(?)::uuid){$lock}",
                [json_encode($ids, JSON_THROW_ON_ERROR)],
            )
            ->await();
        $records = [];
        while (false !== ($row = $rows->fetchAssociative())) {
            /** @var array{id: string, subject: ?string, category: ?string, value_type: ?string, payload: ?string} $row */
            $records[$row['id']] = null === $row['subject']
                ? null
                : [
                    'subject' => $row['subject'],
                    'category' => $row['category'] ?? throw new \UnexpectedValueException(
                        'Missing personal data category.',
                    ),
                    'type' => $row['value_type'],
                    'value' => $row['payload'] ?? throw new \UnexpectedValueException('Missing personal data payload.'),
                ];
        }

        return $records;
    }

    public function apply(#[\SensitiveParameter] array $records, array $erasures): void
    {
        if (!$this->connection->transactions()->isTransactionActive()) {
            throw new \LogicException('Flush personal data inside the application transaction.');
        }
        if (
            [] !== $erasures
            && [] !== $this->copies
            && 'read committed' !== $this->connection->query('SHOW transaction_isolation')->await()->fetchOne()
        ) {
            throw new \LogicException('Erasing copies requires READ COMMITTED.');
        }

        // Acquire every subject in one order, including previously unseen subjects.
        $subjects = $erasures;
        foreach ($records as $record) {
            if (null === $record) {
                continue;
            }
            $subjects[$record['subject']] ??= new \stdClass();
        }
        // NULL closes the entire subject. Concatenation unions category sets and propagates permanent closure.
        $inserted = $this->connection
            ->execute(
                <<<SQL
                    WITH claimed AS (
                        INSERT INTO {$this->tablePrefix}subjects AS s (subject, erased)
                        SELECT key, CASE WHEN jsonb_exists(value, '*') THEN NULL ELSE value END
                        FROM jsonb_each(?) ORDER BY key
                        ON CONFLICT (subject) DO UPDATE SET erased = s.erased || excluded.erased
                        RETURNING subject, erased
                    ), incoming AS (
                        SELECT key::uuid AS id, value->>'subject' AS subject, value->>'category' AS category,
                               value->>'type' AS value_type, (value->>'value')::jsonb AS payload
                        FROM jsonb_each(?)
                    )
                    INSERT INTO {$this->tablePrefix}records (id, subject, category, value_type, payload)
                    SELECT * FROM incoming WHERE NOT EXISTS (
                        SELECT FROM incoming JOIN claimed USING (subject)
                        WHERE erased IS NULL OR jsonb_exists(erased, category)
                    )
                    SQL,
                [
                    json_encode((object) $subjects, JSON_THROW_ON_ERROR),
                    json_encode((object) $records, JSON_THROW_ON_ERROR),
                ],
            )
            ->await();
        if ($inserted !== count($records)) {
            throw new SubjectErased('Cannot record personal data after erasure.');
        }

        if ([] !== $erasures) {
            $this->erase($erasures);
        }
    }

    /** @param Erasures $erasures */
    private function erase(array $erasures): void
    {
        // A fresh snapshot sees records committed while waiting for the subject locks.
        $table = $this->tablePrefix . 'records';
        $update = "UPDATE {$table} SET subject = NULL, category = NULL, value_type = NULL, payload = NULL";
        $filter = "WHERE subject = key AND jsonb_exists_any(value, ARRAY['*', category])";
        $params = [json_encode($erasures, JSON_THROW_ON_ERROR)];
        if ([] === $this->copies) {
            $this->connection->execute("{$update} FROM jsonb_each(?) {$filter}", $params);
            return;
        }
        // Lock versions in the same order as copy readers. Return a single UUID array.
        $batch = $this->connection
            ->query(<<<SQL
                WITH targets AS (
                    SELECT id FROM {$table}, jsonb_each(?) {$filter} ORDER BY id FOR UPDATE OF {$table}
                ), erased AS (
                    {$update} WHERE id IN (SELECT id FROM targets) RETURNING id
                )
                SELECT array_agg(id) FROM erased
                SQL, $params)
            ->await()
            ->fetchOne();
        if (null === $batch) {
            return;
        }

        // The UPDATE may have waited for a copier. Only a later statement sees its writes.
        $this->connection->pipeline(function () use ($batch): void {
            foreach ($this->copies as $copy) {
                $action = [] === $copy->clear
                    ? "DELETE FROM \"{$copy->table}\""
                    : "UPDATE \"{$copy->table}\" SET "
                    . implode(', ', array_map(static fn($c) => "\"{$c}\" = NULL", $copy->clear));
                $matches = array_map(static fn($c) => "\"{$c}\" = ANY(?::uuid[])", $copy->references);
                $this->connection->execute(
                    $action . ' WHERE ' . implode(' OR ', $matches),
                    array_fill(0, count($matches), $batch),
                );
            }
        });
    }
}
