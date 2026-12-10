<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Benchmark;

use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\Events\Attribute\Event as EventAttribute;
use Ultra\EventStore\BucketHasher;
use Ultra\EventStore\Event;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

if (
    !in_array(count($argv), [3, 4], true)
    || !in_array($argv[1], ['query-streams', 'hstore'], true)
    || !ctype_digit($argv[2])
    || isset($argv[3]) && (!ctype_digit($argv[3]) || (int) $argv[3] < 1)
) {
    throw new \InvalidArgumentException('Usage: php partition-append.php query-streams|hstore OTHER_EVENTS [SAMPLES]');
}
$variant = $argv[1];
$otherEvents = (int) $argv[2];
$samples = isset($argv[3]) ? (int) $argv[3] : 31;
$history = 1000;
$warmups = 3;
$prefix = 'bench_event_';
$target = 'target';
$bucket = BucketHasher::bucketFor($target);
$neighbors = [];
for ($i = 0; count($neighbors) < 16; ++$i) {
    $candidate = 'neighbor-' . $i;
    if ($bucket === BucketHasher::bucketFor($candidate)) {
        $neighbors[] = $candidate;
    }
}

$db = PostgresConnectionSupport::connection(
    getenv('ULTRA_TEST_POSTGRES_DSN') ?: 'pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test',
);
$schema = 'partition_append_bench_' . bin2hex(random_bytes(6));
$db->executeStatement('CREATE SCHEMA ' . $schema);
try {
    $db->executeStatement('SET search_path TO ' . $schema . ', public');
    $eventSchema = PostgresTestSupport::schemaForImplementation($prefix, $variant);
    $cacheSchema = new PostgresCacheRefreshSchema();
    foreach ([
        ...$eventSchema->createStatements(),
        ...$cacheSchema->createStatements(),
        'CREATE TABLE partition_counts (id text PRIMARY KEY, event_count integer NOT NULL)',
    ] as $statement) {
        $db->executeStatement($statement);
    }
    $eventStore = PostgresTestSupport::storeForImplementation($db, $prefix, $variant);
    $model = new PartitionCounter($db);
    $runtime = new ProjectionRuntime($model, new UltraNormalizer());
    $implementation = new PostgresProjectionImplementation($db);
    $refresh = $implementation->createRefresh($eventStore, new ProjectionCatalog($runtime));
    $projection = new ProjectingEventStore($eventStore, $refresh);
    $refresh->activate($runtime->projectionId());
    $registeredRequest = (int) $db->fetchOne('SELECT max(id) FROM cache_refresh_request');

    // Interleave the target history with bursts from the colliding partitions.
    for ($i = 0; $i < $history; ++$i) {
        $count = intdiv(($i + 1) * $otherEvents, $history) - intdiv($i * $otherEvents, $history);
        $eventStore->append([
            ...array_fill(0, $count, movement($neighbors[$i % count($neighbors)])),
            movement($target),
        ]);
    }
    $db->executeStatement('VACUUM (ANALYZE) bench_event_events');
    if ('query-streams' === $variant) {
        $db->executeStatement('VACUUM (ANALYZE) bench_event_event_domain_ids');
    }
    $lastSeedSequence = (int) $db->fetchOne('SELECT max(sequence) FROM bench_event_events');
    $probe = [movement($target)];

    $measure = static function (bool $consolidated) use (
        $db,
        $variant,
        $samples,
        $warmups,
        $projection,
        $model,
        $probe,
        $history,
        $target,
        $lastSeedSequence,
        $registeredRequest,
    ): array {
        $times = [];
        for ($i = 0; $i < ($samples + $warmups); ++$i) {
            $model->applied = 0;
            $started = hrtime(true);
            $projection->append($probe);
            $elapsedMs = (hrtime(true) - $started) / 1e6;
            if ($i >= $warmups) {
                $times[] = $elapsedMs;
            }

            if (
                $model->applied !== ($consolidated ? 1 : $history + 1)
                || ($history + 1) !== (int) $db->fetchOne('SELECT event_count FROM partition_counts WHERE id = ?', [
                    $target,
                ])
            ) {
                throw new \RuntimeException('The measured append applied an unexpected number of events.');
            }
            $db->transactional(static function () use (
                $db,
                $variant,
                $consolidated,
                $history,
                $target,
                $lastSeedSequence,
                $registeredRequest,
            ): void {
                // Reset only the measured append in this isolated benchmark schema.
                if ('query-streams' === $variant) {
                    $db->executeStatement('DELETE FROM bench_event_event_domain_ids WHERE sequence > ?', [
                        $lastSeedSequence,
                    ]);
                }
                $db->executeStatement('DELETE FROM bench_event_events WHERE sequence > ?', [$lastSeedSequence]);
                $db->executeStatement('DELETE FROM cache_refresh_tag_cursor');
                $db->executeStatement('DELETE FROM cache_refresh_request WHERE id > ?', [$registeredRequest]);
                if ($consolidated) {
                    $db->executeStatement('UPDATE partition_counts SET event_count = ? WHERE id = ?', [
                        $history,
                        $target,
                    ]);
                } else {
                    $db->executeStatement('DELETE FROM partition_counts WHERE id = ?', [$target]);
                }
            });
        }
        sort($times, SORT_NUMERIC);
        return [
            'p50_ms' => $times[(int) ceil(0.50 * $samples) - 1],
            'p95_ms' => $times[(int) ceil(0.95 * $samples) - 1],
        ];
    };

    $cold = $measure(false);
    $buildStarted = hrtime(true);
    $refresh->worker()->drain();
    $buildMs = (hrtime(true) - $buildStarted) / 1e6;
    if (
        ($history + $otherEvents) !== (int) $db->fetchOne('SELECT sum(event_count) FROM partition_counts')
        || 0 !== (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_request')
        || null === $db->fetchOne('SELECT cursor FROM cache_refresh_work')
    ) {
        throw new \RuntimeException('Backfill did not consolidate the seeded history.');
    }
    $warm = $measure(true);

    echo
        json_encode([
            'store' => $variant,
            'postgres' => $db->fetchOne('SHOW server_version'),
            'bucket' => $bucket,
            'partition_history' => $history,
            'other_events_in_bucket' => $otherEvents,
            'samples_per_phase' => $samples,
            'cold' => $cold,
            'consolidated' => $warm,
            'build_ms' => $buildMs,
            'cold_over_consolidated_p50' => $cold['p50_ms'] / $warm['p50_ms'],
        ], JSON_THROW_ON_ERROR),
        PHP_EOL;
} finally {
    $db->executeStatement('DROP SCHEMA ' . $schema . ' CASCADE');
    $db->close();
}

function movement(string $id): Event
{
    return new Event(PartitionMovement::TYPE, ['partitionId' => $id], ['partitionId' => $id]);
}

#[EventAttribute(PartitionMovement::TYPE)]
final readonly class PartitionMovement
{
    public const string TYPE = 'benchmark.partition.movement';

    public function __construct(
        public string $partitionId,
    ) {}
}

#[Projection(name: 'benchmark_partition_count', partitionBy: 'partitionId', synchronous: true)]
final class PartitionCounter
{
    public int $applied = 0;

    /** @var array<array-key, int> */
    private array $pending = [];

    public function __construct(
        private readonly Connection $connection,
    ) {}

    #[ProjectionHandler]
    public function onMovement(PartitionMovement $event): void
    {
        $id = $event->partitionId;
        $this->pending[$id] = ($this->pending[$id] ?? 0) + 1;
        ++$this->applied;
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        foreach ($this->pending as $id => $count) {
            $this->connection->executeStatement(
                'INSERT INTO partition_counts (id, event_count) VALUES (?, ?)
                 ON CONFLICT (id) DO UPDATE SET event_count = partition_counts.event_count + EXCLUDED.event_count',
                [(string) $id, $count],
            );
        }
        $this->pending = [];
    }
}
