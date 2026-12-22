<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Sequential;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Execute instructions in caller order. A reconciliation expands to one delete and one upsert per retained row.
 * Uses its own session. No Ultra mapping, plan, codec or expression evaluation.
 *
 * @phpstan-type Row array<string, mixed>
 * @phpstan-type Key array{string, string}
 * @phpstan-type Condition array{string, 'equals'|'atLeast', mixed}
 * @phpstan-type Step array{'insert'|'insertIfAbsent'|'upsert', Key, Row}
 *     |array{'delete'|'deleteIfPresent', Key}
 *     |array{'update'|'updateIfPresent', Key, Row, 3?: Condition}
 *     |array{'increment', Key, int, 3?: Condition}
 *     |array{'append'|'add'|'remove'|'merge', Key, mixed}
 *     |array{'incrementJsonKey', Key, string, int}
 *     |array{'reconcile', ?string, list<Row>}
 * @phpstan-type Result array{error: ?string, rows: list<Row>}
 */
final readonly class SequentialPostgres
{
    public function __construct(
        private Connection $db,
    ) {
        $db->executeStatement(<<<'SQL'
            CREATE TEMP TABLE sequential_rows (
                owner text NOT NULL, id text NOT NULL, status text, note text,
                units integer NOT NULL DEFAULT 0, payload jsonb, PRIMARY KEY (owner, id)
            )
            SQL);
    }

    /**
     * @param list<Row> $initial
     * @param list<Step> $steps
     * @return Result
     */
    public function run(array $initial, array $steps): array
    {
        $this->db->beginTransaction();
        try {
            foreach ($initial as $row) {
                $this->write('insert', $row);
            }
            $this->db->createSavepoint('seeded');
            $error = null;
            try {
                foreach ($steps as $step) {
                    $this->execute($step);
                }
            } catch (DriverException $e) {
                $error = $e->getSQLState();
                if (!in_array($error, ['23505', '23502', '22003', '22P02', '22023'], true)) {
                    throw $e;
                }
                $this->db->rollbackSavepoint('seeded');
            }
            $rows = $this->db->fetchFirstColumn(
                'SELECT to_jsonb(r)::text FROM pg_temp.sequential_rows r ORDER BY owner COLLATE "C", id COLLATE "C"',
            );
            return [
                'error' => $error,
                'rows' => array_map(
                    static fn(string $json): array => (array) json_decode($json, flags: JSON_THROW_ON_ERROR),
                    $rows,
                ),
            ];
        } finally {
            $this->db->rollBack();
        }
    }

    /** Use PostgreSQL equality for JSONB numbers, ordered arrays and unordered object keys.
     * @param Result $expected
     * @param Result $actual
     */
    public function matches(array $expected, array $actual): bool
    {
        return 1 === (int) $this->db->fetchOne('SELECT CASE WHEN ?::jsonb = ?::jsonb THEN 1 ELSE 0 END', [
            self::json($expected),
            self::json($actual),
        ]);
    }

    /** @param Step $step */
    private function execute(array $step): void
    {
        [$op, $target] = $step;
        if ('reconcile' === $op) {
            $this->reconcile($target, $step[2]);
            return;
        }

        [$owner, $id] = $target;
        $where = ' WHERE owner = ? AND id = ?';
        $table = 'pg_temp.sequential_rows';
        if ('delete' === $op || 'deleteIfPresent' === $op) {
            $this->db->executeStatement("DELETE FROM $table$where", $target);
            return;
        }
        if (in_array($op, ['insert', 'insertIfAbsent', 'upsert'], true)) {
            $this->write($op, ['owner' => $owner, 'id' => $id] + $step[2]);
            return;
        }

        $value = $step[2];
        $list = "COALESCE(payload, '[]'::jsonb)";
        $item = 'CAST(? AS jsonb)';
        $elements = "jsonb_array_elements($list) WITH ORDINALITY AS e(v, n)";
        [$set, $params] = match ($op) {
            'update', 'updateIfPresent' => [
                implode(', ', array_map(
                    fn(string $c): string => $this->db->quoteSingleIdentifier($c) . ' = ?',
                    array_keys($value),
                )),
                $this->params($value),
            ],
            'increment' => ['units = units + ?::bigint', [$value]],
            'append' => [
                "payload = CASE WHEN jsonb_array_length($list) >= 0 THEN $list || jsonb_build_array($item) END",
                [self::json($value)],
            ],
            'add' => [
                "payload = CASE WHEN EXISTS (SELECT 1 FROM $elements WHERE v = $item)
                    THEN payload ELSE $list || jsonb_build_array($item) END",
                [self::json($value), self::json($value)],
            ],
            'remove' => [
                "payload = COALESCE((SELECT jsonb_agg(v ORDER BY n) FROM $elements WHERE v <> $item), '[]'::jsonb)",
                [self::json($value)],
            ],
            'merge' => ["payload = payload || $item", [self::json($value)]],
            'incrementJsonKey' => [
                "payload = jsonb_set(payload, ARRAY[?::text], to_jsonb(
                    (CASE WHEN jsonb_typeof(payload -> ?::text) = 'number' THEN payload ->> ?::text
                        ELSE 'invalid counter' END)::bigint + ?::bigint))",
                [$value, $value, $value, $step[3]],
            ],
        };
        if (isset($step[3]) && is_array($step[3])) {
            [$column, $comparison, $operand] = $step[3];
            $operator = match ($comparison) {
                'equals' => 'IS NOT DISTINCT FROM',
                'atLeast' => '>=',
            };
            $where .= ' AND ' . $this->db->quoteSingleIdentifier($column) . " $operator ?";
            $target[] = $this->params([$column => $operand])[0];
        }
        $this->db->executeStatement("UPDATE $table SET $set$where", [...$params, ...$target]);
    }

    /** @param Row $row */
    private function write(string $op, array $row): void
    {
        $names = array_map($this->db->quoteSingleIdentifier(...), array_keys($row));
        $fields = array_map(
            $this->db->quoteSingleIdentifier(...),
            array_keys(array_diff_key($row, ['owner' => true, 'id' => true])),
        );
        $sql =
            'INSERT INTO pg_temp.sequential_rows ('
            . implode(', ', $names)
            . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?'))
            . ')';
        if ('insert' !== $op) {
            $sql .= ' ON CONFLICT (owner, id) DO ';
            $sql .=
                'insertIfAbsent' === $op || [] === $fields
                    ? 'NOTHING'
                    : 'UPDATE SET '
                    . implode(', ', array_map(static fn(string $c): string => "$c = EXCLUDED.$c", $fields));
        }
        $this->db->executeStatement($sql, $this->params($row));
    }

    /** @param list<Row> $rows */
    private function reconcile(?string $owner, array $rows): void
    {
        $sql = 'DELETE FROM pg_temp.sequential_rows WHERE ';
        $sql .= null === $owner ? 'TRUE' : 'owner = ?';
        $params = null === $owner ? [] : [$owner];
        foreach ($rows as $row) {
            $sql .= ' AND (owner, id) <> (?, ?)';
            $params[] = $row['owner'];
            $params[] = $row['id'];
        }
        $this->db->executeStatement($sql, $params);
        foreach ($rows as $row) {
            $this->write('upsert', $row);
        }
    }

    /** @param Row $values @return list<mixed> */
    private function params(array $values): array
    {
        if (isset($values['payload'])) {
            $values['payload'] = self::json($values['payload']);
        }
        return array_values($values);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
