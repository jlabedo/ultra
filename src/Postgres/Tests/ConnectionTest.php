<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use InvalidArgumentException;
use Ultra\Postgres\Connection;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;

final class ConnectionTest extends PostgresTestCase
{
    public function test_session_tracks_server_parameters_and_transaction_state_even_for_sql_commands(): void
    {
        self::assertSame($this->db->query('SELECT pg_backend_pid()')->fetchColumn(), $this->db->getPid());
        self::assertSame('UTF8', $this->db->parameterStatus('client_encoding'));
        $this->db->exec('BEGIN');
        self::assertTrue($this->db->inTransaction());
        $this->db->exec("SET LOCAL application_name = 'temporary'");
        self::assertSame('temporary', $this->db->parameterStatus('application_name'));
        $this->db->rollBack();
        self::assertFalse($this->db->inTransaction());
        self::assertNotSame('temporary', $this->db->parameterStatus('application_name'));
        $this->db->beginTransaction();
        $this->db->commit();
        self::assertFalse($this->db->inTransaction());
        $this->db->close();
        $this->expectException(PostgresException::class);
        $this->db->query('SELECT 1');
    }

    public function test_fetch_defaults_apply_to_queries_prepared_statements_and_pipeline_results(): void
    {
        $db = new Connection($this->dsn, options: [
            Connection::ATTR_DEFAULT_FETCH_MODE => Result::FETCH_NUM,
            Connection::ATTR_TIMEOUT => 15,
        ]);
        self::assertSame('pgsql', $db->getAttribute(Connection::ATTR_DRIVER_NAME));
        self::assertSame(15, $db->getAttribute(Connection::ATTR_TIMEOUT));
        self::assertSame(
            $db->query('SHOW server_version')->fetchColumn(),
            $db->getAttribute(Connection::ATTR_SERVER_VERSION),
        );
        $statement = $db->prepare('SELECT 2 AS n');
        self::assertSame([1], $db->query('SELECT 1')->fetch());
        $statement->execute();
        self::assertSame([2], $statement->fetch());
        self::assertSame([2], $db->pipeline([$statement])[0]->fetch());
        $db->setAttribute(Connection::ATTR_DEFAULT_FETCH_MODE, Result::FETCH_ASSOC);
        self::assertSame(['n' => 3], $db->query('SELECT 3 AS n')->fetch());
    }

    public function test_metadata_can_prepare_a_statement_before_execution_without_running_it(): void
    {
        $this->db->exec('CREATE TEMP SEQUENCE seen');
        $statement = $this->db->prepare("SELECT nextval('seen') AS n, ?::int AS value");
        $count = 'SELECT count(*) FROM pg_prepared_statements';
        self::assertSame(0, $this->db->query($count)->fetchColumn());
        self::assertSame(2, $statement->columnCount());
        self::assertSame('value', $statement->getColumnMeta(1)['name']);
        self::assertSame(1, $this->db->query($count)->fetchColumn());
        self::assertSame(['n' => 1, 'value' => 42], $statement->executeQuery([42])->fetch());
        self::assertSame(2, $statement->columnCount());
    }

    public function test_releasing_a_named_statement_preserves_results_and_allows_preparing_it_again(): void
    {
        $statement = $this->db->prepare('SELECT ?::integer AS n');
        $statement->execute([1]);
        $statement->release();
        $statement->release();
        self::assertSame(0, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
        self::assertSame(['n' => 1], $statement->fetch());
        self::assertSame(['n' => 2], $statement->executeQuery([2])->fetch());
        self::assertSame(1, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
    }

    public function test_first_execution_can_be_retried_after_parse_and_bind_errors(): void
    {
        $statement = $this->db->prepare('SELECT n FROM pg_temp.retry WHERE n = ?');
        try {
            $statement->execute([1]);
            self::fail('Expected missing table.');
        } catch (PostgresException $error) {
            self::assertSame('42P01', $error->sqlState);
            self::assertSame('42P01', $statement->errorCode());
        }

        $this->db->exec('CREATE TEMP TABLE retry (n integer); INSERT INTO retry VALUES (1)');
        try {
            $statement->execute(['invalid']);
            self::fail('Expected invalid integer.');
        } catch (PostgresException $error) {
            self::assertSame('22P02', $error->sqlState);
        }

        $statement->execute([1]);
        self::assertSame(['n' => 1], $statement->fetch());
        self::assertSame('00000', $statement->errorCode());
        self::assertSame(1, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
    }

    public function test_anonymous_statements_remain_independent_across_queries_and_pipelines(): void
    {
        $statement = $this->db->prepare('SELECT ?::integer AS n', named: false);
        self::assertSame('n', $statement->getColumnMeta(0)['name']);
        $this->db->query('SELECT ?::text', ['other']);
        $statement->execute([1]);
        self::assertSame(['n' => 1], $statement->fetch());
        [$a, $b, $c] = $this->db->pipeline([[$statement, [2]], 'SELECT true', [$statement, [3]]]);
        self::assertSame(['n' => 2], $a->fetch());
        self::assertTrue($b->fetchColumn());
        self::assertSame(['n' => 3], $c->fetch());
        self::assertSame(0, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
    }

    public function test_prepared_bindings_keep_references_and_binary_values_separate_from_sql(): void
    {
        $statement = $this->db->prepare('SELECT :a::int + :a AS total, :b::bytea AS bytes, :c::text AS label');
        $i = 12;
        $bytes = "\0\xff'\\";
        $text = "a'; SELECT 2; -- \\é";
        $statement->bindValue(':c', $text);
        $statement->bindParam('a', $i);
        $statement->bindValue('b', $bytes, Statement::PARAM_LOB);
        $statement->execute();
        self::assertSame(['total' => 24, 'bytes' => $bytes, 'label' => $text], $statement->fetch());
        $i = 15;
        $statement->execute();
        self::assertSame(30, $statement->fetchColumn());
        self::assertFalse($statement->fetch());
        self::assertSame(3, $statement->columnCount());
        self::assertSame(17, $statement->getColumnMeta(1)['pgsql:oid']);
        self::assertSame(1, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
        unset($statement);
        self::assertSame(0, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
        self::assertSame($text, $this->db->query('SELECT ' . $this->db->quote($text))->fetchColumn());
        self::assertSame('"a""b"', $this->db->escapeIdentifier('a"b'));
    }

    public function test_markers_respect_literals_comments_casts_and_json_operators(): void
    {
        $statement = $this->db->prepare(<<<'SQL'
            SELECT '?' AS "?:name", ':it''s', E'\'?', $tag$? :a$tag$, $$:foo$$,
                   /* ? /* :x */ ? */ ?::int, -- ?
                   '{"x":true}'::jsonb ?? ?::text
            SQL);
        $statement->execute([42, 'x']);
        self::assertSame(['?', ":it's", "'?", '? :a', ':foo', 42, true], $statement->fetch(Result::FETCH_NUM));
        self::assertSame(5, $this->db->query('SELECT $2::int - $1::int', [8, 13])->fetchColumn());
        $this->expectException(InvalidArgumentException::class);
        $this->db->prepare('SELECT :a, ?');
    }

    public function test_result_modes_and_multiple_rowsets_preserve_nulls_and_false_values(): void
    {
        $result = $this->db->query('SELECT false, NULL, 2.5::float8, 123.450::numeric; SELECT 1 AS a, 2 AS b');
        self::assertSame([false, null, 2.5, '123.450'], $result->fetch(Result::FETCH_NUM));
        self::assertTrue($result->nextRowset());
        $result->bindColumn('b', $b);
        self::assertSame(1, $result->fetchObject()->a);
        self::assertSame(2, $b);
        self::assertFalse($result->nextRowset());
        $pairs = $this->db->query("VALUES ('a', 1), ('b', 2)");
        self::assertSame(['a' => 1, 'b' => 2], $pairs->fetchAll(Result::FETCH_KEY_PAIR));
        $bools = $this->db->query('VALUES (false), (true), (null)', Result::FETCH_COLUMN);
        self::assertSame([false, true, null], iterator_to_array($bools));
    }

    public function test_associative_fetch_consumes_duplicate_aliases_and_preserves_bound_positions(): void
    {
        $statement = $this->db->prepare(<<<'SQL'
            SELECT n AS id, n + 1 AS "0", NULLIF(n, 2)::text AS id, n % 2 = 0 AS active
            FROM generate_series(1, 3) AS n
            SQL);
        $statement->execute();
        self::assertSame(['id' => '1', 0 => 2, 'active' => false], $statement->fetch());
        $remaining = [
            ['id' => null, 0 => 3, 'active' => true],
            ['id' => '3', 0 => 4, 'active' => false],
        ];
        self::assertSame($remaining, $statement->fetchAll());
        self::assertSame([], $statement->fetchAll());

        $statement->bindColumn(1, $first);
        $statement->bindColumn(3, $third);
        $statement->execute();
        self::assertSame([1, 2, '1', false], $statement->fetch(Result::FETCH_NUM));
        self::assertSame($remaining, $statement->fetchAll(Result::FETCH_ASSOC));
        self::assertSame(3, $first);
        self::assertSame('3', $third);
    }

    public function test_bulk_fetch_resumes_after_partial_reads_and_reuses_both_layouts(): void
    {
        $statement = $this->db->prepare(<<<'SQL'
            SELECT n AS "0", NULLIF(n, 2)::text AS label, n = 2 AS active,
                   '-9223372036854775808'::bigint AS low, '4294967295'::oid AS oid,
                   'Infinity'::float8 AS high, 1.250::numeric AS price
            FROM generate_series(1, 3) AS n
            SQL);
        $expected = [];
        for ($i = 1; $i <= 3; ++$i) {
            $expected[] = [
                0 => $i,
                'label' => 2 === $i ? null : (string) $i,
                'active' => 2 === $i,
                'low' => PHP_INT_MIN,
                'oid' => 4_294_967_295,
                'high' => INF,
                'price' => '1.250',
            ];
        }

        $result = $statement->executeQuery();
        self::assertSame($expected[0], $result->fetch());
        self::assertSame(array_map(array_values(...), array_slice($expected, 1)), $result->fetchAll(Result::FETCH_NUM));
        self::assertFalse($result->fetch());
        self::assertSame([], $result->fetchAll());

        $result = $statement->executeQuery();
        self::assertSame('1', $result->fetchColumn(1));
        self::assertSame(array_slice($expected, 1), $result->fetchAll());
        self::assertSame($expected, $statement->executeQuery()->fetchAll());
    }

    public function test_bulk_column_decoders_preserve_nulls_and_native_types_across_rowsets(): void
    {
        $result = $this->db->query(<<<'SQL'
            VALUES (1::bigint), (NULL), (-9223372036854775807), (0);
            VALUES (true), (false), (NULL);
            VALUES ('Infinity'::float8), ('-Infinity'), ('NaN'), (NULL);
            VALUES (decode('00ff', 'hex')), (NULL), (decode('', 'hex'));
            VALUES (1.250::numeric), (NULL), (0.000)
            SQL);
        $result->setFetchMode(Result::FETCH_COLUMN);
        self::assertSame(1, $result->fetchColumn());
        self::assertSame([null, -9223372036854775807, 0], $result->fetchAll());
        self::assertTrue($result->nextRowset());
        self::assertSame([true, false, null], $result->fetchAll());
        self::assertTrue($result->nextRowset());
        [$positive, $negative, $nan, $null] = $result->fetchAll();
        self::assertSame(INF, $positive);
        self::assertSame(-INF, $negative);
        self::assertNan($nan);
        self::assertNull($null);
        self::assertTrue($result->nextRowset());
        self::assertSame(["\0\xff", null, ''], $result->fetchAll());
        self::assertTrue($result->nextRowset());
        self::assertSame(['1.250', null, '0.000'], $result->fetchAll());
        self::assertFalse($result->nextRowset());
    }

    public function test_fetch_column_skips_other_fields_and_still_updates_bindings(): void
    {
        $rows = $this->db->query(<<<'SQL'
            SELECT * FROM (VALUES
                (1, NULL::text, false, decode('00ff', 'hex')),
                (2, '', true, NULL),
                (3, 'a', false, NULL),
                (4, 'b', true, NULL)
            ) AS items(id, label, active, payload) ORDER BY id
            SQL);
        self::assertSame("\0\xff", $rows->fetchColumn(3));
        self::assertTrue($rows->fetchColumn(2));
        self::assertNull($rows->fetchColumn(3));
        $rows->bindColumn('label', $label);
        self::assertSame(4, $rows->fetchColumn());
        self::assertSame('b', $label);
        self::assertFalse($rows->fetchColumn());
    }

    public function test_bulk_column_fetch_resumes_at_the_cursor_and_updates_bound_columns(): void
    {
        $statement = $this->db->prepare("VALUES (?::text), (NULL), (''), ('last')");
        $statement->execute(['first']);
        self::assertSame('first', $statement->fetchColumn());
        self::assertSame([null, '', 'last'], $statement->fetchAll(Result::FETCH_COLUMN));
        self::assertFalse($statement->fetchColumn());

        $statement->bindColumn(1, $value);
        $statement->execute(['again']);
        self::assertSame(['again', null, '', 'last'], $statement->fetchAll(Result::FETCH_COLUMN));
        self::assertSame('last', $value);
    }

    public function test_default_column_fetch_preserves_the_selected_index_and_explicit_overrides(): void
    {
        $statement = $this->db->prepare("VALUES (1, true, 'a'), (2, false, 'b'), (3, NULL, 'c')");
        $statement->setFetchMode(Result::FETCH_COLUMN, 1);
        $statement->execute();
        self::assertTrue($statement->fetch());
        self::assertSame([false, null], $statement->fetchAll());
        self::assertFalse($statement->fetch());

        $statement->execute();
        self::assertSame(['a', 'b', 'c'], $statement->fetchAll(Result::FETCH_COLUMN, 2));
        $statement->bindColumn(1, $id);
        $statement->execute();
        self::assertSame([true, false, null], $statement->fetchAll());
        self::assertSame(3, $id);
    }

    public function test_repeated_sql_uses_the_current_column_types_and_preserves_earlier_results(): void
    {
        $this->db->exec('CREATE TEMP TABLE changing (value integer); INSERT INTO changing VALUES (42)');
        $sql = 'SELECT value FROM changing WHERE value::text = ?';
        $first = $this->db->query($sql, ['42']);
        self::assertSame(42, $this->db->query($sql, ['42'])->fetchColumn());
        $this->db->exec('ALTER TABLE changing ALTER COLUMN value TYPE text USING value::text');
        $second = $this->db->query($sql, ['42']);
        self::assertSame(25, $second->getColumnMeta(0)['pgsql:oid']);
        self::assertSame('42', $second->fetchColumn());
        self::assertSame(23, $first->getColumnMeta(0)['pgsql:oid']);
        self::assertSame(42, $first->fetchColumn());
    }

    public function test_command_counts_sequence_values_and_error_details_survive_statement_reuse(): void
    {
        $this->db->exec('CREATE TEMP TABLE items (id serial, label text UNIQUE)');
        $statement = $this->db->prepare('INSERT INTO items (label) VALUES (?)');
        $statement->execute(['a']);
        self::assertSame(1, $statement->rowCount());
        self::assertSame('1', $this->db->lastInsertId());
        self::assertSame('1', $this->db->lastInsertId('items_id_seq'));
        try {
            $statement->execute(['a']);
            self::fail('Expected unique violation.');
        } catch (PostgresException $error) {
            self::assertSame('23505', $error->sqlState);
            self::assertSame('items', $error->fields['t']);
            self::assertSame('23505', $statement->errorCode());
            self::assertSame($statement->errorInfo(), $this->db->errorInfo());
        }
        $statement->execute(['b']);
        self::assertSame('00000', $statement->errorCode());
        self::assertSame(2, $this->db->exec('DELETE FROM items'));
    }

    public function test_repeated_commands_keep_their_own_counts_and_only_simple_queries_chain_results(): void
    {
        $this->db->exec('CREATE TEMP TABLE counts (id integer)');
        $sql = 'INSERT INTO counts SELECT generate_series(1, ?::integer)';
        $first = $this->db->query($sql, [3]);
        self::assertSame(0, $this->db->exec($sql, [0]));
        self::assertSame(1, $this->db->exec($sql, [1]));
        self::assertSame(3, $first->rowCount());
        self::assertSame(0, $first->columnCount());
        self::assertFalse($first->nextRowset());
        self::assertSame(3, $this->db->exec('DELETE FROM counts WHERE id = 3; DELETE FROM counts'));
    }

    public function test_notifications_at_commit_preserve_the_command_count_and_transaction_status(): void
    {
        $channel = 'done_' . $this->db->getPid();
        $this->db->exec("LISTEN {$channel}");
        $this->db->exec('CREATE TEMP TABLE events (id int)');
        $statement = $this->db->prepare('INSERT INTO events SELECT n FROM generate_series(1, ?) AS n');
        self::assertSame(0, $statement->columnCount());
        [$notify, $insert] = $this->db->pipeline([
            ['SELECT pg_notify(?, ?)', [$channel, 'done']],
            [$statement, [3]],
        ]);

        self::assertSame(1, $notify->columnCount());
        self::assertSame(3, $insert->rowCount());
        self::assertSame('done', $this->db->getNotify()['payload']);
        self::assertFalse($this->db->inTransaction());
        self::assertSame(0, $statement->executeQuery([0])->rowCount());
    }

    public function test_notifications_are_received_both_during_and_between_queries(): void
    {
        $other = new Connection($this->dsn);
        $channel = 'ultra_' . $this->db->getPid();
        $this->db->exec("LISTEN {$channel}");
        self::assertFalse($this->db->getNotify());
        $other->query("SELECT pg_notify(?, 'first')", [$channel]);
        self::assertSame(
            ['message' => $channel, 'pid' => $other->getPid(), 'payload' => 'first'],
            $this->db->getNotify(1000),
        );
        $this->db->exec("NOTIFY {$channel}, 'second'");
        self::assertSame('second', $this->db->getNotify()['payload']);
    }
}
