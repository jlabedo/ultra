<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\Dbal\Connection;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\Event as JournalEvent;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Postgres\Connection as Client;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;

require __DIR__ . '/vendor/autoload.php';

#[Event('course.opened')]
final readonly class CourseOpened
{
    public function __construct(
        public string $id,
    ) {}
}

#[Projection('courses', partitionBy: 'course')]
final class Courses
{
    public bool $fail = true;
    public ?string $sqlState = null;

    public function __construct(
        private readonly Connection $db,
    ) {}

    #[ProjectionHandler]
    public function opened(CourseOpened $event): void
    {
        $this->db->execute('INSERT INTO courses VALUES (?)', [$event->id])->await();
        if ($this->fail) {
            try {
                $this->db->execute('SELECT 1 / 0')->await();
            } catch (DatabaseException $error) {
                $this->sqlState = $error->sqlState;
                throw $error;
            }
        }
    }
}

if (InstalledVersions::isInstalled('doctrine/dbal') || InstalledVersions::isInstalled('ultra/postgres-dbal')) {
    throw new LogicException('A native projection must work without Doctrine.');
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
}

$db = new NativeConnection(new Client($dsn));
$schema = 'native_projection_' . bin2hex(random_bytes(6));
$db->execute('CREATE SCHEMA ' . $schema);
try {
    $db->execute('SET search_path TO ' . $schema)->await();
    foreach ([new PostgresEventStoreQueryStreamsSchema(), new PostgresCacheRefreshSchema()] as $storage) {
        foreach ($storage->createStatements() as $statement) {
            $db->execute($statement)->await();
        }
    }
    $db->execute('CREATE TABLE courses (id text PRIMARY KEY)')->await();
    $courses = new Courses($db);
    $runtime = new ProjectionRuntime($courses, new UltraNormalizer(__DIR__ . '/generated'));
    $journal = new PostgresEventStoreQueryStreams($db);
    $refresh = new PostgresProjectionImplementation($db)->createRefresh($journal, new ProjectionCatalog($runtime));
    $events = new ProjectingEventStore($journal, $refresh);
    $events->append([new JournalEvent('course.opened', ['id' => '42'], ['course' => '42'])]);
    $worker = $refresh->worker();
    if (!$worker->processOne() || false !== $db->query('TABLE courses')->await()->fetchOne()) {
        throw new LogicException('The failed projection must leave no partial writes.');
    }
    $error = $db->query('SELECT last_error FROM cache_refresh_request WHERE failures = 1')->await()->fetchOne();
    if ('22012' !== $courses->sqlState || !is_string($error) || '' === $error) {
        throw new LogicException('Expected a retry after the SQL error, got ' . var_export($error, true));
    }
    $courses->fail = false;
    $db->execute('UPDATE cache_refresh_request SET retry_at = now()')->await();
    $worker->drain();
    if (
        [['42']] !== $db->query('TABLE courses')->await()->fetchAllNumeric()
        || 0 !== $db->query('SELECT count(*) FROM cache_refresh_request')->await()->fetchOne()
    ) {
        throw new LogicException('The worker must apply the event exactly once and finish the traversal.');
    }
} finally {
    $db->execute('DROP SCHEMA ' . $schema . ' CASCADE')->await();
}

echo "Consumer smoke passed.\n";
