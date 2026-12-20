<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\Attribute\AsValue;
use Ultra\Mapper\UltraNormalizer;
use Ultra\PersonalData\CopyTable;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

#[AsValue]
final readonly class Label
{
    public function __construct(
        public string $text,
    ) {}
}

#[Event('parcel.registered')]
final readonly class ParcelRegistered
{
    /**
     * @param Reference<Label> $recipient
     * @param Reference<Label> $street
     */
    public function __construct(
        public string $parcel,
        public Reference $recipient,
        public Reference $street,
    ) {}
}

#[Projection(name: 'parcels', partitionBy: 'parcel')]
final class ParcelDirectory
{
    /** @var list<ParcelRegistered> */
    private array $page = [];

    public function __construct(
        private readonly Connection $db,
        private readonly PersonalData $data,
    ) {}

    #[ProjectionHandler]
    public function register(ParcelRegistered $event): void
    {
        $this->page[] = $event;
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        $page = $this->page;
        $this->page = [];
        $refs = [];
        foreach ($page as $event) {
            $refs[$event->recipient->id] = $event->recipient;
            $refs[$event->street->id] = $event->street;
        }
        $labels = $this->data->resolveManyForCopy($refs);
        $rows = [];
        foreach ($page as $event) {
            $rows[] = [
                'parcel' => $event->parcel,
                'recipient_ref' => $event->recipient->id,
                'street_ref' => $event->street->id,
                'recipient' => $labels[$event->recipient->id]?->text,
                'street' => $labels[$event->street->id]?->text,
            ];
        }

        // One immutable registration per parcel. A search document needs both values.
        $this->db->executeStatement(
            <<<'SQL'
                WITH page AS (
                    SELECT * FROM jsonb_to_recordset(?) AS r(
                        parcel text, recipient_ref uuid, street_ref uuid, recipient text, street text
                    )
                ), registered AS (
                    INSERT INTO parcels SELECT parcel, recipient_ref, recipient FROM page
                )
                INSERT INTO parcel_search
                SELECT parcel, recipient_ref, street_ref, recipient || ' ' || street
                FROM page WHERE recipient IS NOT NULL AND street IS NOT NULL
                SQL,
            [json_encode($rows, JSON_THROW_ON_ERROR)],
        );
    }
}

$count = (int) ($argv[1] ?? 10_001);
if ($count < 2) {
    throw new InvalidArgumentException('Use at least two parcels.');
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
$mapper = new UltraNormalizer(generationNamespace: 'PersonalDataExamples\\Parcels');
$storage = new PostgresPersonalDataStorage($sqlConnection, $prefix, copies: [
    new CopyTable('parcel_search', ['recipient_ref', 'street_ref']),
    new CopyTable('parcels', ['recipient_ref'], clear: ['recipient']),
]);
$data = new PersonalData($storage, $mapper, ['label.v1' => Label::class]);
$work = new UnitOfWork([$journal, $data], $sqlConnection->transactions());
$customer = new Subject('customer', '1');

try {
    foreach ([...$schema->createStatements(), ...$storage::createStatements($prefix)] as $sql) {
        $db->executeStatement($sql);
    }
    $db->executeStatement('CREATE TEMP TABLE parcels (parcel text PRIMARY KEY, recipient_ref uuid, recipient text)');
    $db->executeStatement(
        'CREATE TEMP TABLE parcel_search (parcel text PRIMARY KEY, recipient_ref uuid, street_ref uuid, document text)',
    );
    $db->executeStatement('CREATE INDEX ON parcels (recipient_ref)');
    $db->executeStatement('CREATE INDEX ON parcel_search (recipient_ref)');
    $db->executeStatement('CREATE INDEX ON parcel_search (street_ref)');
    $db->executeStatement("CREATE INDEX ON parcel_search USING gin (to_tsvector('simple', document))");

    // Every fifth parcel belongs to the same customer. Reuse the name across address versions.
    $name = $data->record($customer, 'identity', new Label('Ada'));
    for ($offset = 0; $offset < $count; $offset += 500) {
        $events = [];
        $end = min($offset + 500, $count);
        for ($i = $offset; $i < $end; ++$i) {
            $subject = 0 === ($i % 5) ? $customer : new Subject('customer', (string) ($i + 1));
            $recipient = $subject === $customer ? $name : $data->record($subject, 'identity', new Label("Person {$i}"));
            $street = $data->record($subject, 'address', new Label("Cedar Street {$i}"));
            $event = new ParcelRegistered((string) $i, $recipient, $street);
            $payload = $mapper->toScalar($event);
            if ($payload !== ['parcel' => (string) $i, 'recipient' => $recipient->id, 'street' => $street->id]) {
                throw new RuntimeException('Parcel events must contain only identifiers.');
            }
            $events[] = new StoredEvent('parcel.registered', $payload, ['parcel' => (string) $i]);
        }
        $journal->append($events);
        $work->flush();
    }

    $rebuild = static function () use ($db, $store, $mapper, $data): void {
        $db->executeStatement('TRUNCATE pg_temp.parcels, pg_temp.parcel_search');
        $projection = new ProjectionRuntime(new ParcelDirectory($db, $data), $mapper);
        $from = null;
        do {
            $page = $store->load(StreamQuery::all(), $from, batchSize: 500)->await();
            $db->transactional(fn() => $projection->applyBatch($page->events));
            $from = $page->checkpoint;
        } while ($page->hasMore);
    };
    $affected = intdiv($count + 4, 5);
    $check = static function (string $step, int $matches, int $names) use ($db, $count, $affected): void {
        $actual = $db->fetchOne(
            "SELECT count(*) FROM parcel_search WHERE to_tsvector('simple', document) @@ plainto_tsquery('simple', 'Ada Cedar')",
        );
        if (
            $matches !== (int) $actual
            || $names !== (int) $db->fetchOne("SELECT count(*) FROM parcels WHERE recipient = 'Ada'")
            || $count !== (int) $db->fetchOne('SELECT count(*) FROM parcels')
            || ($count - $affected + $matches) !== (int) $db->fetchOne('SELECT count(*) FROM parcel_search')
        ) {
            throw new RuntimeException("Unexpected copies after {$step}.");
        }
        printf("%s. %d search results, %d copied names, %d parcels\n", $step, $matches, $names, $count);
    };
    $start = hrtime(true);
    $rebuild();
    printf("Build %.1f ms\n", (hrtime(true) - $start) / 1e6);
    $check('Registered', $affected, $affected);
    $db->executeStatement('ANALYZE parcels');
    $db->executeStatement('ANALYZE parcel_search');
    $db->executeStatement("ANALYZE {$prefix}records");
    $start = hrtime(true);
    $work->run(fn() => $data->erase($customer, 'address'));
    printf("Erase %d address versions %.1f ms\n", $affected, (hrtime(true) - $start) / 1e6);
    $check('Address erased', 0, $affected);
    $rebuild();
    $check('Replayed', 0, $affected);
    $start = hrtime(true);
    $work->run(fn() => $data->erase($customer));
    printf("Clear %d copies of one recipient %.1f ms\n", $affected, (hrtime(true) - $start) / 1e6);
    $check('Customer erased', 0, 0);
    $rebuild();
    $check('Replayed again', 0, 0);
} finally {
    foreach ([...$schema->dropStatements(), "DROP TABLE IF EXISTS {$prefix}records, {$prefix}subjects"] as $sql) {
        $db->executeStatement($sql);
    }
}
