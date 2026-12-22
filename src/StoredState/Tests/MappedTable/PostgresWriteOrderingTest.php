<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceEntry;
use Ultra\Testing\SqlTraceMiddleware;

/** @internal */
#[CoversNothing]
final class PostgresWriteOrderingTest extends TestCase
{
    private Connection $connection;
    private SqlTrace $trace;

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            static::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to check PostgreSQL write ordering.');
        }
        $this->trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($this->trace)]);
        $this->connection = PostgresConnectionSupport::connection($dsn, $configuration);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    public function test_independent_updates_share_one_statement_despite_an_unrelated_unique_index(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE bookings (id INT PRIMARY KEY, seat INT UNIQUE NOT NULL, total INT NOT NULL)',
        );
        $this->connection->executeStatement('INSERT INTO bookings VALUES (1, 1, 0), (2, 2, 0)');
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'bookings',
                columns: [
                    new ColumnDefinition('id', type: 'integer'),
                    new ColumnDefinition('seat', type: 'integer'),
                    new ColumnDefinition('total', type: 'integer'),
                ],
                primaryKey: ['id'],
                indexes: [new IndexDefinition('bookings_seat_key', columns: ['seat'], unique: true)],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['bookings' => $rows], $adapter);
        $this->trace->clear();
        $rows->withKey(1)->update(['total' => 1]);
        $rows->withKey(2)->update(['total' => 2]);
        $rows->withKey(1)->update(['total' => 3]);
        $this->connection->transactional($unit->flush(...));
        static::assertCount(1, array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertSame([3, 2], $this->connection->fetchFirstColumn('SELECT total FROM bookings ORDER BY id'));
    }

    #[TestWith([new BatchedRowMapping(mergeWrites: false)], 'journal order without merging')]
    #[TestWith([new OptimisticRowMapping()], 'sorted optimistic plan')]
    public function test_a_unique_value_is_released_before_its_reassignment(BatchedRowMapping|OptimisticRowMapping $mapping): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE bookings (id INT PRIMARY KEY, seat INT UNIQUE NOT NULL)',
        );
        $this->connection->executeStatement('INSERT INTO bookings VALUES (1, 1), (2, 2)');
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'bookings',
                columns: [
                    new ColumnDefinition('id', type: 'integer'),
                    new ColumnDefinition('seat', type: 'integer'),
                ],
                primaryKey: ['id'],
                indexes: [new IndexDefinition('bookings_seat_key', columns: ['seat'], unique: true)],
                attributes: [$mapping],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['bookings' => $rows], $adapter);
        if ($rows instanceof BatchedRowSet) {
            $rows->withKey(2)->update(['seat' => 3]);
            $rows->withKey(1)->update(['seat' => 2]);
            $expected = [2, 3];
        } else {
            $rows->withKey(2)->setColumn('seat', 1);
            $rows->withKey(1)->setColumn('seat', 3);
            $expected = [3, 1];
        }
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        // The query plan can happen to visit rows in the right order even with one UPDATE.
        $updates = array_filter($this->trace->entries(), static fn(SqlTraceEntry $entry): bool => str_starts_with(
            $entry->sql ?? '',
            'UPDATE ',
        ));
        static::assertCount(2, $updates);
        static::assertSame($expected, $this->connection->fetchFirstColumn('SELECT seat FROM bookings ORDER BY id'));
    }

    #[TestWith(['serial'])]
    #[TestWith(['bigserial'])]
    #[TestWith(['smallserial'])]
    #[TestWith(['serial2'])]
    #[TestWith(['serial4'])]
    #[TestWith(['SERIAL8'])]
    public function test_implicit_sequence_numbers_follow_the_creation_order(string $type): void
    {
        $this->connection->executeStatement("CREATE TEMP TABLE tickets (id INT PRIMARY KEY, number {$type})");
        [$tickets, $unit] = $this->tickets(new ColumnDefinition('number', type: $type));
        $tickets->withKey(1)->insert();
        $tickets->withKey(2)->upsert();
        $tickets->withKey(3)->insert();
        $this->connection->transactional($unit->flush(...));
        static::assertSame([1, 2, 3], $this->connection->fetchFirstColumn('SELECT number FROM tickets ORDER BY id'));
    }

    #[TestWith([true, 1], 'cancel a transient creation')]
    #[TestWith([false, 2], 'consume both sequence values in order')]
    public function test_only_executed_insertions_consume_sequence_numbers(bool $mergeWrites, int $number): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE tickets (id INT PRIMARY KEY, number BIGSERIAL)');
        [$tickets, $unit] = $this->tickets(new ColumnDefinition('number', type: 'bigserial'), $mergeWrites);
        $tickets->withKey(1)->insert();
        $tickets->withKey(1)->delete();
        $tickets->withKey(2)->insert();
        $this->connection->transactional($unit->flush(...));
        static::assertSame([[2, $number]], $this->connection->fetchAllNumeric('SELECT id, number FROM tickets'));
    }

    public function test_a_default_sees_an_update_to_a_row_deleted_later(): void
    {
        [$tickets, $unit] = $this->ticketsNumberedFromExistingRows();
        $this->connection->executeStatement('INSERT INTO tickets VALUES (1, 10)');
        $tickets->withKey(1)->update(['number' => 20]);
        $tickets->withKey(2)->insert();
        $tickets->withKey(1)->delete();
        $this->connection->transactional($unit->flush(...));
        static::assertSame([[2, 21]], $this->connection->fetchAllNumeric('SELECT id, number FROM tickets'));
    }

    public function test_a_default_sees_the_previous_insert_even_when_both_have_the_same_shape(): void
    {
        [$tickets, $unit] = $this->ticketsNumberedFromExistingRows();
        $tickets->withKey(1)->insert();
        $tickets->withKey(2)->insert();
        $this->connection->transactional($unit->flush(...));
        static::assertSame([1, 2], $this->connection->fetchFirstColumn('SELECT number FROM tickets ORDER BY id'));
    }

    /** @return array{BatchedRowSet, MappedTableUnitOfWork} */
    private function ticketsNumberedFromExistingRows(): array
    {
        $this->connection->executeStatement('CREATE TEMP TABLE tickets (id INT PRIMARY KEY, number INT NOT NULL)');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.next_ticket() RETURNS integer LANGUAGE sql STABLE AS $$
                SELECT coalesce(max(number), 0) + 1 FROM pg_temp.tickets
            $$
            SQL);
        $this->connection->executeStatement(
            'ALTER TABLE tickets ALTER COLUMN number SET DEFAULT pg_temp.next_ticket()',
        );
        return $this->tickets(
            new ColumnDefinition('number', type: 'integer', defaultExpression: 'pg_temp.next_ticket()'),
        );
    }

    /** @return array{BatchedRowSet, MappedTableUnitOfWork} */
    private function tickets(ColumnDefinition $number, bool $mergeWrites = false): array
    {
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $tickets = $adapter->compileRowSet(
            new TableDefinition(
                'tickets',
                columns: [new ColumnDefinition('id', type: 'integer'), $number],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping(mergeWrites: $mergeWrites)],
            ),
        )();
        static::assertInstanceOf(BatchedRowSet::class, $tickets);
        return [$tickets, new MappedTableUnitOfWork(['tickets' => $tickets], $adapter)];
    }
}
