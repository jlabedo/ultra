<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowMapping;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SqlType;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;

abstract class RowSetTestCase extends TestCase
{
    /** @var list<RowSetFixture> */
    private array $fixtures = [];

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'in memory' => ['memory'];
        yield 'Postgres' => ['postgres'];
    }

    /** @return iterable<string, array{string}> */
    public static function flushBackends(): iterable
    {
        yield from self::backends();
        yield 'Postgres pipeline' => ['pipeline'];
        yield 'Postgres one command per pipeline' => ['strict'];
    }

    protected static function postgresDsn(?string $scheme): string
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run the Postgres guarantee cases.');
        }

        return null === $scheme ? $dsn : $scheme . substr($dsn, strpos($dsn, ':'));
    }

    /** Use a dedicated session for tests that inspect server state or install temporary objects. */
    protected function pipelineFixture(int $size): RowSetFixture
    {
        $db = PostgresConnectionSupport::connection(self::postgresDsn('ultra-pgsql'));

        return $this->fixture(
            'pipeline',
            storage: $db,
            adapter: new PostgresMappedTableAdapter(new DoctrineConnection($db, pipelineSize: $size)),
        );
    }

    /** @param list<string> $keyColumns @param array<string, ColumnDefinition|ColumnType|SqlType|string> $columnTypes */
    protected function fixture(
        string $backend = 'memory',
        array $keyColumns = ['id'],
        array $columnTypes = [],
        bool $protectAbsentKeys = false,
        Connection|InMemoryRowDatabase|null $storage = null,
        ?MappedTableAdapter $adapter = null,
    ): RowSetFixture {
        if (null === $storage && in_array($backend, ['postgres', 'pipeline', 'strict'], true)) {
            $pipeline = 'postgres' !== $backend;
            $storage = PostgresConnectionSupport::sharedConnection(self::postgresDsn($pipeline ? 'ultra-pgsql' : null));
            if ($pipeline) {
                $adapter ??= 'strict' === $backend
                    ? new PostgresMappedTableAdapter(new DoctrineConnection($storage, pipelineSize: 1))
                    : new PostgresMappedTableAdapter(new DoctrineConnection($storage, pipelineSize: 64));
            }
        }
        $storage ??= new InMemoryRowDatabase();
        $fixture = new RowSetFixture(
            $storage,
            'ultra_guarantees_' . bin2hex(random_bytes(4)),
            $keyColumns,
            $columnTypes,
            $protectAbsentKeys,
            $adapter,
        );
        $this->fixtures[] = $fixture;
        return $fixture;
    }

    /** @return array{RowSetFixture, MappedRowSet} */
    protected function ownedRows(string $backend, bool $protectAbsentKeys = false): array
    {
        $keys = ['tenant', 'owner', 'id'];
        $fixture = $this->fixture($backend, $keys);

        $schema = new SchemaDefinition([
            new TableDefinition(
                $fixture->tableName,
                columns: [
                    new ColumnDefinition('tenant', type: ColumnType::Text),
                    new ColumnDefinition('owner', type: ColumnType::Text),
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: $keys,
                attributes: [new RowMapping(ownerColumns: ['tenant', 'owner'], protectAbsentKeys: $protectAbsentKeys)],
            ),
        ]);
        $rows = $fixture->adapter->compileRowSet($schema->table($fixture->tableName))();

        return [$fixture, $rows];
    }

    protected function stock(string $backend, bool $protectAbsentKeys = false): RowSetFixture
    {
        return $this->fixture(
            $backend,
            columnTypes: [
                'units' => new ColumnDefinition('units', type: ColumnType::Int32),
                'event_count' => new ColumnDefinition('event_count', type: ColumnType::Int64),
            ],
            protectAbsentKeys: $protectAbsentKeys,
        );
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->fixtures) as $fixture) {
                $fixture->close();
            }
        } finally {
            $this->fixtures = [];
            parent::tearDown();
        }
    }
}
