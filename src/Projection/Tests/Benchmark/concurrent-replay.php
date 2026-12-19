<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Benchmark;

use Doctrine\DBAL\Configuration;
use Symfony\Component\Process\Process;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

// Run the identical workload against any installed checkout supporting ProjectingEventStore.
$checkout = realpath($argv[1] ?? dirname(__DIR__, 4));
require $checkout . '/vendor/autoload.php';
require_once __DIR__ . '/PartitionCounter.php';

$trace = '--trace' === ($argv[2] ?? null) ? new SqlTrace() : null;
$config = new Configuration();
if (null !== $trace) {
    $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
}
$child = isset($argv[2]) && null === $trace;
$schema = $child ? $argv[2] : 'refresh_bench_' . bin2hex(random_bytes(6));
if (!preg_match('/^refresh_bench_[a-f0-9]{12}$/D', $schema)) {
    throw new \InvalidArgumentException('Invalid benchmark schema.');
}
$db = PostgresConnectionSupport::connection(
    getenv('ULTRA_TEST_POSTGRES_DSN') ?: 'pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test',
    $config,
);
if (!$child) {
    $db->executeStatement('CREATE SCHEMA ' . $schema);
}
try {
    $db->executeStatement('SET search_path TO ' . $schema);
    if (!$child) {
        foreach ([
            ...PostgresTestSupport::schemaForImplementation('bench_', 'query-streams')->createStatements(),
            ...new PostgresCacheRefreshSchema()->createStatements(),
            'CREATE TABLE partition_counts (id text PRIMARY KEY, event_count integer NOT NULL)',
        ] as $statement) {
            $db->executeStatement($statement);
        }
    }
    $events = PostgresTestSupport::storeForImplementation($db, 'bench_', 'query-streams');
    $runtime = new ProjectionRuntime(new PartitionCounter($db), new UltraNormalizer());
    $refresh = new PostgresProjectionImplementation(
        method_exists(PostgresProjectionImplementation::class, 'createCache') ? PostgresTestSupport::sql($db) : $db,
    )->createRefresh($events, new ProjectionCatalog($runtime), 32);
    $worker = $refresh->worker();
    if ($child) {
        if (!$worker->processOne()) {
            throw new \RuntimeException('Expected an initial traversal.');
        }
        echo "started\n";
        $worker->drain();
        return;
    }
    $store = new ProjectingEventStore($events, $refresh);
    $batch = array_map(static fn(int $i) => movement('p' . $i), range(1, 32));
    for ($i = 0; $i < 128; ++$i) {
        $events->append($batch);
    }
    $refresh->activate($runtime->projectionId());
    $process = new Process([PHP_BINARY, __FILE__, $checkout, $schema]);
    $process->start();
    if (!$process->waitUntil(static fn(string $type, string $data): bool => str_contains($data, 'started'))) {
        throw new \RuntimeException($process->getErrorOutput());
    }

    $times = [];
    $trace?->clear();
    $start = hrtime(true);
    foreach ([...$batch, ...$batch] as $event) {
        $before = hrtime(true);
        $store->append([$event]);
        $times[] = (hrtime(true) - $before) / 1e6;
    }
    $overlap = $process->isRunning();
    $calls = null === $trace ? [] : ['append_postgres_calls' => count($trace->entries())];
    if (0 !== $process->wait()) {
        throw new \RuntimeException($process->getErrorOutput());
    }
    $worker->drain();
    $elapsed = (hrtime(true) - $start) / 1e9;
    if (
        32 !== (int) $db->fetchOne('SELECT count(*) FROM partition_counts WHERE event_count = 130')
        || 0 !== (int) $db->fetchOne('SELECT count(*) FROM cache_refresh_request')
    ) {
        throw new \RuntimeException('Unexpected counts or unfinished refresh work.');
    }
    sort($times);
    echo
        json_encode([
            'worker_active_at_last_append' => $overlap,
            'append_p95_ms' => $times[(int) ceil(count($times) * 0.95) - 1],
            'remaining_events_per_second' => (4096 + 64 - 32) / $elapsed,
            'elapsed_seconds' => $elapsed,
            ...$calls,
        ], JSON_THROW_ON_ERROR),
        PHP_EOL;
} finally {
    if (!$child) {
        if (isset($process)) {
            $process->stop();
        }
        $db->executeStatement('DROP SCHEMA ' . $schema . ' CASCADE');
    }
    $db->close();
}
