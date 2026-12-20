<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\Attribute\AsValue;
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
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final readonly class Address
{
    public function __construct(
        public string $street,
    ) {}
}

#[AsValue]
final readonly class PostalCode
{
    public function __construct(
        public string $value,
    ) {
        if (1 !== preg_match('/^[0-9]{5}$/D', $value)) {
            throw new InvalidArgumentException('Expected five digits.');
        }
    }
}

final readonly class Geography
{
    public function __construct(
        public PostalCode $postalCode,
    ) {}
}

#[Event('address.changed')]
final readonly class AddressChanged
{
    /**
     * @param Reference<Address> $address
     * @param Reference<Geography> $geography
     */
    public function __construct(
        public string $customer,
        public Reference $address,
        public Reference $geography,
    ) {}
}

#[Projection(name: 'directory', partitionBy: 'customer')]
final class CustomerDirectory
{
    /** @var array<array-key, array{string, string}> */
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
                SELECT key, (value->>0)::uuid, (value->>1)::uuid FROM json_each(?)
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
$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.');
}
$db = PostgresConnectionSupport::connection($dsn);
$sqlConnection = PostgresTestSupport::sql($db);
$prefix = PostgresTestSupport::uniquePrefix();
$schema = PostgresTestSupport::schemaForImplementation($prefix, 'query-streams');
$store = PostgresTestSupport::storeForImplementation($sqlConnection, $prefix, 'query-streams');
$journal = new EventStoreUnitOfWork($store);
$storage = new PostgresPersonalDataStorage($sqlConnection, $prefix);
$mapper = new UltraNormalizer(generationNamespace: 'PersonalDataExamples\\TypedDirectory');
$data = new PersonalData($storage, $mapper, ['address.v1' => Address::class, 'area.v1' => Geography::class]);
$work = new UnitOfWork([$journal, $data], $sqlConnection->transactions());
$street = new TextIndex('address', 'street', ignoreCase: true);
$postal = new TextIndex('geography', 'postalCode');
$indexes = in_array('--scan', $argv ?? [], true) ? [] : [$street, $postal];

try {
    foreach ([...$schema->createStatements(), ...$storage::createStatements($prefix, $indexes)] as $sql) {
        $db->executeStatement($sql);
    }
    $db->executeStatement('CREATE TEMP TABLE directory (customer text PRIMARY KEY, address uuid, geography uuid)');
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
            $address = new Address($moving ? 'New Street' : "Street {$i}");
            $geography = new Geography(new PostalCode($moving ? '44000' : '01234'));
            $move = new AddressChanged(
                $id,
                $data->record($customer, 'address', $address),
                $data->record($customer, 'geography', $geography),
            );
            $payload = $mapper->toScalar($move);
            if (
                !is_array($payload)
                || $payload !== [
                    'customer' => $id,
                    'address' => $move->address->id,
                    'geography' => $move->geography->id,
                ]
            ) {
                throw new RuntimeException('An event must carry only the customer and reference IDs.');
            }
            $events[] = new StoredEvent('address.changed', $payload, ['customer' => $id]);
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
            $page = $store->load(StreamQuery::all(), $from, batchSize: 500)->await();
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

    // Keep the normalized field names in one view. It holds no copy of either value.
    $db->executeStatement(<<<SQL
        CREATE TEMP VIEW current_addresses AS
        SELECT d.customer, a.payload ->> 'street' AS street, g.payload ->> 'postalCode' AS postal_code
        FROM directory d
        LEFT JOIN {$prefix}records a ON a.id = d.address
            AND a.category = 'address' AND a.value_type = 'address.v1'
        LEFT JOIN {$prefix}records g ON g.id = d.geography
            AND g.category = 'geography' AND g.value_type = 'area.v1'
        SQL);
    $db->executeStatement('CREATE TEMP TABLE postal_zones (postal_code text PRIMARY KEY, zone text)');
    $db->executeStatement("INSERT INTO postal_zones VALUES ('01234', 'East'), ('44000', 'West')");
    $db->executeStatement('ANALYZE postal_zones');

    $find = "SELECT customer FROM directory WHERE address IN ({$storage->matchingReferences($street)})";
    $countByCode = "SELECT count(*) FROM directory WHERE geography IN ({$storage->matchingReferences($postal)})";
    echo implode("\n", $db->fetchFirstColumn("EXPLAIN (ANALYZE, BUFFERS) {$find}", ['NEW STREET'])), "\n";

    $verify = static function (string $step, ?string $street, ?string $code) use (
        $db,
        $find,
        $countByCode,
        $count,
        $mapper,
        $data,
    ): void {
        $row = $db->fetchAssociative("SELECT * FROM directory WHERE customer = '1'");
        if (false === $row) {
            throw new RuntimeException('Missing directory entry.');
        }
        $current = $mapper->fromScalar($row, AddressChanged::class);
        [$address, $geography] = $data->resolveMany([$current->address, $current->geography]);
        $details = $db->fetchNumeric('SELECT street, postal_code FROM current_addresses WHERE customer = ?', ['1']);
        $start = hrtime(true);
        $zones = $db->fetchAllKeyValue(<<<SQL
            SELECT z.zone, count(*)
            FROM current_addresses c
            JOIN postal_zones z ON z.postal_code = c.postal_code
            GROUP BY z.zone ORDER BY z.zone
            SQL);
        $elapsed = (hrtime(true) - $start) / 1e6;
        $zones = array_map('intval', $zones);
        $expected = ['East' => $count - 1];
        if (null !== $code) {
            $expected['West'] = 1;
        }
        if (
            null !== $address && !$address instanceof Address
            || null !== $geography && !$geography instanceof Geography
            || $address?->street !== $street
            || $geography?->postalCode->value !== $code
            || [$street, $code] !== $details
            || $expected !== $zones
            || [] !== $db->fetchFirstColumn($find, ['Street 1'])
            || (null === $street ? [] : ['1']) !== $db->fetchFirstColumn($find, ['NEW STREET'])
            || (null === $code ? 0 : 1) !== (int) $db->fetchOne($countByCode, ['44000'])
            || ($count - 1) !== (int) $db->fetchOne($countByCode, ['01234'])
        ) {
            throw new RuntimeException("{$step} returned unexpected customer details, matches or zone counts.");
        }
        printf("%s. Customers by zone %s in %.2f ms\n", $step, json_encode($zones, JSON_THROW_ON_ERROR), $elapsed);
    };
    $verify('After move', 'New Street', '44000');
    $customer = new Subject('customer', '1');
    $work->run(fn() => $data->erase($customer, 'address'));
    $verify('After address erasure', null, '44000');
    $rebuild();
    $verify('After replay', null, '44000');
    $work->run(fn() => $data->erase($customer));
    $verify('After subject erasure', null, null);
} finally {
    $db->executeStatement('DROP VIEW IF EXISTS pg_temp.current_addresses');
    foreach ([...$schema->dropStatements(), "DROP TABLE IF EXISTS {$prefix}records, {$prefix}subjects"] as $sql) {
        $db->executeStatement($sql);
    }
}
