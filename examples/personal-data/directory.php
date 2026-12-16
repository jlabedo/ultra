<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\PersonalData_Postgres\TextIndex;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

#[Event('address.changed')]
final readonly class AddressChanged
{
    public function __construct(
        public string $customer,
        public Reference $address,
        public Reference $geography,
    ) {}
}

#[Projection(name: 'directory', partitionBy: 'customer')]
final class CustomerDirectory
{
    private array $updates = [];

    public function __construct(
        private readonly Connection $db,
    ) {}

    #[ProjectionHandler]
    public function moved(AddressChanged $event): void
    {
        $this->updates[$event->customer] = [$event->address->id, $event->geography->id];
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO directory (customer, address, geography)
                SELECT key, value->>0, value->>1 FROM json_each(?)
                ON CONFLICT (customer) DO UPDATE SET address = excluded.address, geography = excluded.geography
                SQL,
            [json_encode((object) $this->updates, JSON_THROW_ON_ERROR)],
        );
        $this->updates = [];
    }
}

$count = (int) ($argv[1] ?? 10_000);
if ($count < 2) {
    throw new InvalidArgumentException('Use at least two customers.');
}
$db = PostgresConnectionSupport::connection(
    getenv('ULTRA_TEST_POSTGRES_DSN') ?: throw new RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.'),
);
$prefix = PostgresTestSupport::uniquePrefix();
$schema = PostgresTestSupport::schemaForImplementation($prefix, 'query-streams');
$store = PostgresTestSupport::storeForImplementation($db, $prefix, 'query-streams');
$journal = new EventStoreUnitOfWork($store);
$storage = new PostgresPersonalDataStorage($db, $prefix);
$data = new PersonalData($storage);
$work = new UnitOfWork([$journal, $data], new DbalTransactionManager($db));
$mapper = new UltraNormalizer(generationNamespace: 'PersonalDataExamples\\Directory');
$street = new TextIndex('address', 'street', ignoreCase: true);
$postal = new TextIndex('geography', 'postalCode');
$indexes = in_array('--scan', $argv, true) ? [] : [$street, $postal];

try {
    foreach ([...$schema->createStatements(), ...$storage::createStatements($prefix, $indexes)] as $sql) {
        $db->executeStatement($sql);
    }
    $db->executeStatement('CREATE TEMP TABLE directory (customer text PRIMARY KEY, address text, geography text)');
    $db->executeStatement('CREATE INDEX ON directory (address)');
    $db->executeStatement('CREATE INDEX ON directory (geography)');

    // The last event moves the first customer. The journal keeps both sets of references.
    $start = hrtime(true);
    for ($offset = 1; $offset <= ($count + 1); $offset += 500) {
        $events = [];
        for ($i = $offset; $i < min($offset + 500, $count + 2); ++$i) {
            $moving = $i > $count;
            $id = $moving ? '1' : (string) $i;
            $customer = new Subject('customer', $id);
            $address = $data->record($customer, 'address', ['street' => $moving ? 'New Street' : "Street {$i}"]);
            $geography = $data->record($customer, 'geography', ['postalCode' => $moving ? '44000' : '01234']);
            $move = new AddressChanged($id, $address, $geography);
            $events[] = new StoredEvent('address.changed', $mapper->toScalar($move), ['customer' => $id]);
        }
        $journal->append($events);
        $work->flush();
    }
    printf("%d customers, %d text indexes. Append %.1f ms\n", $count, count($indexes), (hrtime(true) - $start) / 1e6);

    $rebuild = static function () use ($db, $store, $mapper, $count): void {
        $db->executeStatement('TRUNCATE pg_temp.directory');
        $runtime = new ProjectionRuntime(new CustomerDirectory($db), $mapper);
        $from = null;
        do {
            $page = $store->load(StreamQuery::all(), $from, batchSize: 500);
            $runtime->applyBatch($page->events);
            $from = $page->checkpoint;
        } while ($page->hasMore);
        if ($count !== (int) $db->fetchOne('SELECT count(*) FROM directory')) {
            throw new RuntimeException('Unexpected directory size.');
        }
    };
    $rebuild();
    foreach ($storage::schema($prefix, $indexes)->tables as $table) {
        $db->executeStatement("ANALYZE {$table->name}");
    }
    $db->executeStatement('ANALYZE directory');
    $find = "SELECT customer FROM directory WHERE address IN ({$storage->matchingReferences($street)})";
    $countByCode = "SELECT count(*) FROM directory WHERE geography IN ({$storage->matchingReferences($postal)})";
    echo implode("\n", $db->fetchFirstColumn("EXPLAIN (ANALYZE, BUFFERS) {$find}", ['NEW STREET'])), "\n";

    $verify = static function (array $matches, int $total) use ($db, $find, $countByCode, $count): void {
        if (
            [] !== $db->fetchFirstColumn($find, ['Street 1'])
            || $matches !== $db->fetchFirstColumn($find, ['NEW STREET'])
            || $total !== (int) $db->fetchOne($countByCode, ['44000'])
            || ($count - 1) !== (int) $db->fetchOne($countByCode, ['01234'])
        ) {
            throw new RuntimeException('Search or postal counts diverged from the current references.');
        }
    };
    $verify(['1'], 1);
    $customer = new Subject('customer', '1');
    $work->run(fn() => $data->erase($customer, 'address'));
    $verify([], 1);
    $rebuild();
    $verify([], 1);
    $work->run(fn() => $data->erase($customer));
    $verify([], 0);
    echo "Verified current address, category erasure, replay and full erasure.\n";
} finally {
    foreach ([...$schema->dropStatements(), "DROP TABLE IF EXISTS {$prefix}records, {$prefix}subjects"] as $sql) {
        $db->executeStatement($sql);
    }
}
