<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use InvalidArgumentException;
use RuntimeException;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;

final class TransferTest extends PostgresTestCase
{
    public function test_copy_streams_arbitrary_chunks_and_counts_rows_in_both_directions(): void
    {
        $this->db->exec('CREATE TEMP TABLE transfer (n integer, label text)');
        $from = 'COPY transfer FROM STDIN';
        $to = 'COPY (SELECT * FROM transfer ORDER BY n) TO STDOUT';
        self::assertSame(2, $this->db->copyFrom($from, ["1\ta", "bc\n2\t\\N\n"]));
        $data = '';
        $count = $this->db->copyTo($to, static function (string $chunk) use (&$data): void {
            $data .= $chunk;
        });
        self::assertSame(2, $count);
        self::assertSame("1\tabc\n2\t\\N\n", $data);

        try {
            $this->db->pipeline(["-- comment\n /* a /* b */ */ {$from}", 'SELECT 1']);
            self::fail('COPY cannot be pipelined.');
        } catch (InvalidArgumentException) {
            self::assertSame(2, $this->db->query('SELECT count(*) FROM transfer')->fetchColumn());
        }
    }

    public function test_failed_copy_drains_server_and_rethrows_the_original_exception(): void
    {
        $this->db->exec('CREATE TEMP TABLE transfer (n integer)');
        $chunks = static function (): iterable {
            yield "1\n";
            throw new RuntimeException('source');
        };
        try {
            $this->db->copyFrom('COPY transfer FROM STDIN', $chunks());
            self::fail('Expected producer failure.');
        } catch (RuntimeException $error) {
            self::assertSame('source', $error->getMessage());
        }
        try {
            $this->db->copyFrom('COPY transfer FROM STDIN', ["x\n"]);
            self::fail('Expected integer conversion failure.');
        } catch (PostgresException $error) {
            self::assertSame('22P02', $error->sqlState);
        }
        try {
            $this->db->copyTo('COPY (VALUES (1), (2)) TO STDOUT', static fn() => throw new RuntimeException('sink'));
            self::fail('Expected consumer failure.');
        } catch (RuntimeException $error) {
            self::assertSame('sink', $error->getMessage());
        }
        self::assertSame([], $this->db->query('TABLE transfer')->fetchAll());
    }

    public function test_large_objects_allow_partial_binary_reads_and_writes(): void
    {
        $this->db->beginTransaction();
        $oid = $this->db->lobCreate();
        $this->db->lobWrite($oid, "x\0\0z");
        $this->db->lobWrite($oid, "\xff", 2);
        self::assertSame("\0\xffz", $this->db->lobRead($oid, 1, 10));
        self::assertTrue($this->db->lobUnlink($oid));
        $this->db->rollBack();
    }

    public function test_notice_callbacks_do_not_steal_results_from_the_pipeline(): void
    {
        $notices = [];
        $this->db->setNoticeCallback(static function (string $message) use (&$notices): void {
            $notices[] = $message;
        });
        $this->db->exec(<<<'SQL'
            CREATE FUNCTION pg_temp.emit(n integer) RETURNS integer LANGUAGE plpgsql AS $$
            BEGIN
                IF n = 3 THEN RAISE NOTICE 'halfway'; END IF;
                RETURN n;
            END $$
            SQL);
        $statement = $this->db->prepare("SELECT repeat('x', 5000), pg_temp.emit(n) FROM generate_series(1, ?) AS n");
        [$first, $second, $last] = $this->db->pipeline([
            "DO $$ BEGIN RAISE NOTICE 'hello'; END $$",
            [$statement, [5]],
            [$statement, [2]],
        ]);
        self::assertSame(['hello', 'halfway'], $notices);
        self::assertSame(0, $first->columnCount());
        self::assertSame(range(1, 5), $second->fetchAll(Result::FETCH_COLUMN, 1));
        self::assertSame([1, 2], $last->fetchAll(Result::FETCH_COLUMN, 1));
    }
}
