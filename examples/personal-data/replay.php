<?php

declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final readonly class ReviewName
{
    public function __construct(
        public string $name,
    ) {}
}

$count = (int) ($argv[1] ?? 10_000);
$pageSize = (int) ($argv[2] ?? 500);
$backend = $argv[3] ?? 'query-streams';
$objects = in_array('--objects', $argv ?? [], true);
if ($count < 2 || $pageSize < 1 || $pageSize > 1000) {
    throw new InvalidArgumentException('Use at least two reviews and a page size from 1 to 1000.');
}

$trace = new SqlTrace();
$config = new Configuration();
$config->setMiddlewares([new SqlTraceMiddleware($trace)]);
$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.');
}
$db = PostgresConnectionSupport::connection($dsn, $config);

$prefix = PostgresTestSupport::uniquePrefix();
$schema = PostgresTestSupport::schemaForImplementation($prefix, $backend);
$store = PostgresTestSupport::storeForImplementation($db, $prefix, $backend);
$journal = new EventStoreUnitOfWork($store);
$storage = new PostgresPersonalDataStorage($db, $prefix);
$data = $objects
    ? new PersonalData($storage, new UltraNormalizer(generationNamespace: 'PersonalDataExamples\\Reviews'), [
        'name' => ReviewName::class,
    ])
    : new PersonalData($storage);
$name = static fn(string $text): ReviewName|array => $objects ? new ReviewName($text) : ['name' => $text];
$work = new UnitOfWork([$journal, $data], new DbalTransactionManager($db));
$people = min(1000, $count);

// Each person appears as both author and reviewer. The name can change between reviews.
try {
    foreach ([...$schema->createStatements(), ...PostgresPersonalDataStorage::createStatements($prefix)] as $sql) {
        $db->executeStatement($sql);
    }

    $start = hrtime(true);
    for ($offset = 0; $offset < $count; $offset += $pageSize) {
        $trace->clear();
        $work->run(static function () use ($offset, $pageSize, $count, $journal, $data, $people, $name): void {
            $events = [];
            for ($i = $offset; $i < min($count, $offset + $pageSize); ++$i) {
                $author = (string) ($i % $people);
                $reviewer = (string) (($i + 1) % $people);
                $events[] = new Event(
                    'review.completed',
                    [
                        'authorName' => $data->record(
                            new Subject('person', $author),
                            'identity',
                            $name("Author {$i}"),
                        )->id,
                        'reviewerName' => $data->record(
                            new Subject('person', $reviewer),
                            'identity',
                            $name("Reviewer {$i}"),
                        )->id,
                    ],
                    ['author' => $author, 'reviewer' => $reviewer],
                );
            }
            $journal->append($events);
        });
    }
    printf(
        "%d reviews, %d versions, %s, %s. Append %.1f ms\n",
        $count,
        2 * $count,
        $backend,
        $objects ? 'objects' : 'arrays',
        elapsed($start),
    );
    replay($store, null, $trace, $pageSize, $count, $objects, false);
    replay($store, $data, $trace, $pageSize, $count, $objects, false);

    $start = hrtime(true);
    $work->run(static function () use ($people, $data): void {
        for ($person = 0; $person < $people; $person += 2) {
            $data->erase(new Subject('person', (string) $person));
        }
    });
    printf("Erase %d subjects %.1f ms\n", intdiv($people + 1, 2), elapsed($start));
    replay($store, $data, $trace, $pageSize, $count, $objects, true);
} finally {
    foreach ([...$schema->dropStatements(), "DROP TABLE IF EXISTS {$prefix}records, {$prefix}subjects"] as $sql) {
        $db->executeStatement($sql);
    }
}

function elapsed(int $start): float
{
    return (hrtime(true) - $start) / 1e6;
}

function replay(
    EventStore $store,
    ?PersonalData $data,
    SqlTrace $trace,
    int $size,
    int $count,
    bool $objects,
    bool $erased,
): void {
    $start = hrtime(true);
    $from = null;
    $seen = 0;
    $reads = 0;
    $pages = 0;
    do {
        $trace->clear();
        $page = $store->load(StreamQuery::all(), $from, batchSize: $size);
        $from = $page->checkpoint;
        ++$pages;
        $trace->clear();

        if (null === $data) {
            $seen += count($page->events);
            continue;
        }

        $references = [];
        $expected = [];
        foreach ($page->events as $event) {
            foreach (['author', 'reviewer'] as $role) {
                $references[] = new Reference($event->payload[$role . 'Name']);
                $expected[] = $erased && 0 === ((int) $event->domainIds[$role] % 2)
                    ? null
                    : ucfirst($role) . " {$seen}";
            }
            ++$seen;
        }
        $names = [];
        foreach ($data->resolveMany($references) as $value) {
            $names[] = match (true) {
                null === $value => null,
                $objects && $value instanceof ReviewName => $value->name,
                !$objects && is_array($value) => $value['name'],
                default => throw new RuntimeException("Unexpected representation on page {$pages}."),
            };
        }
        if ($names !== $expected) {
            throw new RuntimeException("Unexpected history on page {$pages}.");
        }
        $reads += count($trace->entries());
    } while ($page->hasMore);

    if ($seen !== $count || $reads !== (null === $data ? 0 : $pages)) {
        throw new RuntimeException('Unexpected event or personal data read count.');
    }
    $mode = match (true) {
        null === $data => 'Facts only',
        $erased => 'After erasure',
        default => 'With names',
    };
    printf("%s %.1f ms, %d pages, %d personal data queries\n", $mode, elapsed($start), $pages, $reads);
}
