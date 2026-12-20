<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use InvalidArgumentException;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;

final class PipelineTest extends PostgresTestCase
{
    public function test_mixed_executions_share_one_implicit_transaction_and_return_independent_results_in_order(): void
    {
        self::assertSame([], $this->db->pipeline([]));
        $this->db->exec('CREATE TEMP TABLE numbers (n integer)');
        $insert = $this->db->prepare('INSERT INTO numbers VALUES (?) RETURNING n, txid_current() AS tx');
        $insert->bindValue(1, 7);
        [$one, $two, $update, $all, $empty] = $this->db->pipeline([
            $insert,
            [$insert, [8]],
            ['UPDATE numbers SET n = n + :increment', ['increment' => 2]],
            'SELECT * FROM numbers ORDER BY n',
            'SELECT 1 AS value WHERE false',
        ]);
        self::assertSame([9, 10], $all->fetchAll(Result::FETCH_COLUMN));
        self::assertSame(2, $update->rowCount());
        self::assertSame(1, $empty->columnCount());
        self::assertSame(0, $empty->rowCount());
        $a = $one->fetch();
        self::assertSame(7, $a['n']);
        self::assertSame(['n' => 8, 'tx' => $a['tx']], $two->fetch());
        self::assertFalse($this->db->isTransactionActive());
    }

    public function test_repeated_descriptions_keep_pipeline_cursors_and_prepared_names_independent(): void
    {
        $sql = 'SELECT ?::integer AS value';
        $previous = $this->db->query($sql, [1]);
        $statement = $this->db->prepare($sql);
        [$one, $two, $three] = $this->db->pipeline([[$sql, [2]], [$statement, [3]], [$sql, [4]]]);

        self::assertSame(5, $statement->executeQuery([5])->fetchColumn());
        self::assertSame(4, $three->fetchColumn());
        self::assertSame(3, $two->fetchColumn());
        self::assertFalse($two->nextRowset());
        self::assertSame(2, $one->fetchColumn());
        self::assertFalse($one->nextRowset());
        self::assertSame(1, $previous->fetchColumn());
    }

    public function test_single_parameters_preserve_byte_lengths_and_bound_types_across_executions(): void
    {
        $sql = 'SELECT :label::text';
        $label = str_repeat("café '?", 2048);
        $prepared = $this->db->prepare($sql);
        $prepared->bindValue('label', '007', Statement::PARAM_INT);
        [$text, $typed, $empty, $integer, $null] = $this->db->pipeline([
            [$sql, ['label' => $label]],
            $prepared,
            [$prepared, [':label' => '']],
            [$sql, ['label' => PHP_INT_MIN]],
            [$prepared, ['label' => null]],
        ]);
        self::assertSame($label, $text->fetchColumn());
        self::assertSame('7', $typed->fetchColumn());
        self::assertSame('', $empty->fetchColumn());
        self::assertSame((string) PHP_INT_MIN, $integer->fetchColumn());
        self::assertNull($null->fetchColumn());
        self::assertSame($label, $prepared->executeQuery(['label' => $label])->fetchColumn());
        self::assertSame('7', $prepared->executeQuery()->fetchColumn());
    }

    public function test_single_text_parameter_rejects_a_zero_byte_before_sending_the_batch(): void
    {
        $this->db->exec('CREATE TEMP SEQUENCE seen');
        try {
            $this->db->pipeline(["SELECT nextval('seen')", ['SELECT ?::text', ["a\0b"]]]);
            self::fail('Expected a binding error.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('PARAM_LOB', $error->getMessage());
        }
        self::assertSame(1, $this->db->query("SELECT nextval('seen')")->fetchColumn());
    }

    public function test_error_rolls_back_implicit_work_skips_the_tail_and_resynchronizes(): void
    {
        $this->db->exec('CREATE TEMP TABLE numbers (n integer UNIQUE); CREATE TEMP SEQUENCE seen');
        try {
            $this->db->pipeline([
                "INSERT INTO numbers VALUES (nextval('seen'))",
                'UPDATE numbers SET n = 2 WHERE false',
                ['INSERT INTO numbers VALUES (?)', [1]],
                "SELECT nextval('seen')",
            ]);
            self::fail('Expected unique violation.');
        } catch (PostgresException $error) {
            self::assertSame(2, $error->pipelineIndex);
            self::assertSame([1, 0], $error->completedRowCounts);
            self::assertSame('23505', $error->sqlState);
        }
        self::assertFalse($this->db->isTransactionActive());
        self::assertSame('1', $this->db->lastInsertId('seen'));
        self::assertSame([], $this->db->query('TABLE numbers')->fetchAll());
    }

    public function test_only_statements_reached_before_a_pipeline_error_are_prepared(): void
    {
        $first = $this->db->prepare('SELECT 10 / ?::int AS quotient');
        $last = $this->db->prepare('SELECT ?::int AS n');
        try {
            $this->db->pipeline([[$first, [0]], [$last, [2]]]);
            self::fail('Expected division by zero.');
        } catch (PostgresException $error) {
            self::assertSame(0, $error->pipelineIndex);
            self::assertSame([], $error->completedRowCounts);
        }
        self::assertSame(1, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
        [$a, $b, $c] = $this->db->pipeline([[$last, [3]], [$first, [2]], [$last, [4]]]);
        self::assertSame(['n' => 3], $a->fetch());
        self::assertSame(['quotient' => 5], $b->fetch());
        self::assertSame(['n' => 4], $c->fetch());
        self::assertSame('n', $last->getColumnMeta(0)['name']);
        self::assertSame(6, $last->executeQuery([6])->fetchColumn());
    }

    public function test_error_after_streamed_rows_discards_the_incomplete_result_and_keeps_the_statement(): void
    {
        $statement = $this->db->prepare("SELECT repeat('x', 5000), 12 / (?::int - n) FROM generate_series(1, 4) AS n");
        try {
            $this->db->pipeline([[$statement, [5]], [$statement, [4]], 'SELECT 1']);
            self::fail('Expected division by zero in the last row.');
        } catch (PostgresException $error) {
            self::assertSame(1, $error->pipelineIndex);
            self::assertSame('22012', $error->sqlState);
            self::assertSame([4], $error->completedRowCounts);
        }

        $statement->execute([5]);
        self::assertSame([3, 4, 6, 12], $statement->fetchAll(Result::FETCH_COLUMN, 1));
    }

    public function test_deferred_failure_at_sync_has_no_command_index_and_preserves_prepared_names(): void
    {
        $this->db->exec('CREATE TEMP TABLE pending (n int UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        $insert = $this->db->prepare('INSERT INTO pending VALUES (?)');
        try {
            $this->db->pipeline([[$insert, [1]], [$insert, [1]]]);
            self::fail('Expected unique violation at Sync.');
        } catch (PostgresException $error) {
            self::assertSame('23505', $error->sqlState);
            self::assertNull($error->pipelineIndex);
            self::assertSame([1, 1], $error->completedRowCounts);
        }

        self::assertFalse($this->db->isTransactionActive());
        self::assertSame([], $this->db->query('TABLE pending')->fetchAll());
        $this->db->beginTransaction();
        [$first, $second] = $this->db->pipeline([[$insert, [1]], [$insert, [2]]]);
        self::assertTrue($this->db->isTransactionActive());
        self::assertSame(1, $first->rowCount());
        self::assertSame(1, $second->rowCount());
        $this->db->rollBack();
    }

    public function test_explicit_transaction_stays_aborted_until_rollback(): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->pipeline(['SELECT 1', 'SELECT 1/0']);
            self::fail('Expected division by zero.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        self::assertTrue($this->db->isTransactionActive());
        $this->db->rollBack();
        self::assertSame(42, $this->db->query('SELECT 42')->fetchColumn());
    }

    public function test_client_binding_failure_sends_nothing(): void
    {
        $this->db->exec('CREATE TEMP SEQUENCE seen');
        $statement = $this->db->prepare("SELECT nextval('seen')");
        try {
            $this->db->pipeline([$statement, ['SELECT ?::int', [1, 2]]]);
            self::fail('Expected a binding error.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $this->db->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn());
            self::assertSame(1, $statement->executeQuery()->fetchColumn());
        }
    }

    public function test_small_batch_drains_a_large_first_reply_before_the_last_bind_and_sync(): void
    {
        // The entire request fits below 16 KiB, but can exceed a Unix socket's send buffer.
        $value = str_repeat('z', 15_900);
        [$first, $last] = $this->db->pipeline([
            "SELECT repeat('x', 2000000)",
            ['SELECT ?::text', [$value]],
        ]);

        self::assertSame($value, $last->fetchColumn());
        self::assertSame(str_repeat('x', 2_000_000), $first->fetchColumn());
        self::assertSame(42, $this->db->query('SELECT 42')->fetchColumn());
    }

    public function test_large_bidirectional_batches_keep_frame_boundaries(): void
    {
        $statement = $this->db->prepare('SELECT ?::text');
        $value = str_repeat('abcdefghij', 10_000);
        $queries = [];
        for ($i = 0; $i < 80; ++$i) {
            $queries[] = [$statement, [$value . $i]];
        }

        $results = $this->db->pipeline($queries);
        self::assertCount(80, $results);
        foreach ($results as $i => $result) {
            self::assertSame($value . $i, $result->fetchColumn());
        }
    }
}
