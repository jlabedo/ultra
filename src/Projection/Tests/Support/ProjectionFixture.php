<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\Postgres\Session as SqlConnection;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;
use Ultra\Transaction\TransactionManager;

final class ProjectionFixture
{
    public readonly EventStore $store;
    public readonly TransactionManager $transactions;
    private readonly \Ultra\Projection\InMemory\InMemoryProjectionImplementation $memory;
    public readonly ?Connection $connection;
    public readonly ?SqlConnection $sql;
    public readonly string $prefix;
    private readonly ClockInterface $clock;
    private ?string $previousSearchPath = null;
    /** @var list<object{createStatements(): list<string>, dropStatements(): list<string>}> */
    private array $schemas = [];
    /** @var list<string> */
    private array $readModels = [];

    public function __construct(string $backend, ?ClockInterface $clock = null)
    {
        $clock ??= new SystemClock();
        $this->clock = $clock;
        $this->prefix = 'projection_guarantees_' . bin2hex(random_bytes(4)) . '_';

        if ('memory' === $backend) {
            $this->connection = null;
            $this->sql = null;
            $storage = new \Ultra\InMemory\InMemoryStorage();
            $this->memory = new \Ultra\Projection\InMemory\InMemoryProjectionImplementation($storage);
            $this->store = new InMemoryEventStore(storage: $storage);
            $this->transactions = new \Ultra\InMemory\InMemoryTransactionManager($storage);
        } else {
            $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
            if (false === $dsn || '' === $dsn) {
                TestCase::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN for Postgres projection guarantees.');
            }
            $this->connection = PostgresConnectionSupport::sharedConnection($dsn);
            $this->sql = PostgresTestSupport::sql($this->connection);
            $eventPrefix = $this->prefix . 'event_';
            $eventStoreImplementation = 'hstore' === $backend ? 'hstore' : 'query-streams';
            $this->schemas = [
                PostgresTestSupport::schemaForImplementation($eventPrefix, $eventStoreImplementation),
            ];
            $statements = [];
            foreach ($this->schemas as $schema) {
                $statements = [...$statements, ...$schema->createStatements()];
            }
            $this->executeSchemaStatements($statements);
            $this->store = PostgresTestSupport::storeForImplementation(
                $this->sql,
                $eventPrefix,
                $eventStoreImplementation,
            );
            $this->transactions = $this->sql->transactions();
        }
        if (null !== $this->connection) {
            $this->installRefreshStorage();
        }
    }

    public function refresh(ProjectionCatalog $catalog): \Ultra\Projection\InMemory\InMemoryProjectionRefresh|\Ultra\Projection_Postgres\PostgresProjectionRefresh
    {
        if (null === $this->connection) {
            return $this->memory->createRefresh($this->store, $catalog, $this->transactions);
        }
        $pg = new PostgresProjectionImplementation($this->sql);
        return $pg->createRefresh($this->store, $catalog, 1);
    }

    public function durableProjection(bool $synchronous = false): DurableProjection
    {
        $table = $this->prefix . 'read_model';
        $this->registerReadModel($table);

        $this->connection->executeStatement(
            'CREATE TABLE '
            . $table
            . ' (position SERIAL PRIMARY KEY, action TEXT NOT NULL, course_id TEXT, name TEXT)',
        );
        $connection = $this->connection ?? throw new \LogicException('A durable projection needs Postgres.');
        return $synchronous
            ? new SynchronousDurableProjection($connection, $table)
            : new DurableProjection($connection, $table);
    }

    public function bufferedProjection(): BufferedProjection
    {
        $courses = $this->prefix . 'buffered_courses';
        $index = $this->prefix . 'buffered_index';
        $this->registerReadModel($courses);
        $this->registerReadModel($index);

        foreach ([$courses, $index] as $table) {
            $this->connection->executeStatement(
                'CREATE TABLE ' . $table . " (id TEXT PRIMARY KEY, name TEXT NOT NULL CHECK (name <> 'rejected'))",
            );
        }
        return new BufferedProjection(
            $this->sql ?? throw new \LogicException('A buffered projection needs Postgres.'),
            $courses,
            $index,
        );
    }

    public function registerReadModel(string $table): void
    {
        $this->readModels[] = $table;
    }

    /** Isolate the cache's fixed table names while keeping the fixture event store visible. */
    public function installRefreshStorage(): void
    {
        $db = $this->connection ?? throw new \LogicException('PostgreSQL fixture required.');
        if (null !== $this->previousSearchPath) {
            return;
        }
        $this->previousSearchPath = (string) $db->fetchOne('SHOW search_path');
        $db->executeStatement('CREATE SCHEMA ' . $this->prefix);
        $db->executeStatement('SET search_path TO ' . $this->prefix . ', ' . $this->previousSearchPath);
        foreach (new \Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema()->createStatements() as $statement) {
            $db->executeStatement($statement);
        }
    }

    public function close(): void
    {
        if (null === $this->connection) {
            return;
        }
        PostgresConnectionSupport::resetSharedConnection($this->connection);
        $statements = [];
        foreach ($this->readModels as $table) {
            $statements[] = 'DROP TABLE IF EXISTS ' . $table;
        }
        foreach (array_reverse($this->schemas) as $schema) {
            $statements = [...$statements, ...$schema->dropStatements()];
        }
        $this->executeSchemaStatements($statements);
        if (null !== $this->previousSearchPath) {
            $this->connection->executeStatement('SET search_path TO ' . $this->previousSearchPath);
            $this->connection->executeStatement('DROP SCHEMA ' . $this->prefix . ' CASCADE');
        }
    }

    /** @param list<string> $statements */
    private function executeSchemaStatements(array $statements): void
    {
        // The native pgsql driver reads one result: a DO block reports every DDL error through it.
        $this->connection->executeStatement(
            "DO \$projection_fixture_ddl\$\nBEGIN\n"
            . implode(";\n", $statements)
            . ";\nEND;\n\$projection_fixture_ddl\$",
        );
    }
}
