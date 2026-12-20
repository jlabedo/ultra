<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Benchmark;

use Doctrine\DBAL\Configuration;
use Symfony\Component\DependencyInjection\Container;
use Ultra\CacheRefresh_Postgres\PostgresCacheRefreshSchema;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\MessageHandling\ReadModelMessageHandler;
use Ultra\Coordination\MessageHandling\WakeReadModelCoordinator;
use Ultra\Coordination_Postgres\Lease\PostgresCoordinatorLeaseSchema;
use Ultra\Coordination_Postgres\Tracking\PostgresDirtyKeyTrackerSchema;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaderNames;
use Ultra\MessageHandling\Async\AsyncHeaders;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;
use Ultra\Postgres_Doctrine\TransactionManager as DoctrineTransactionManager;
use Ultra\Projection\Coordination\ProjectionActivatorInterface;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\Coordination\ProjectionActivityRecorder;
use Ultra\Projection\Coordination\ProjectionCoordinator;
use Ultra\Projection\Coordination\ProjectionMaintenance;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Projection_Postgres\PostgresProjectionRefresh;
use Ultra\Projection_Postgres\PostgresProjectionSegmentSchema;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

// One isolated sample. Run the same script against each installed checkout.
if (
    !in_array(count($argv), [3, 4], true)
    || isset($argv[3]) && '--trace' !== $argv[3]
    || !in_array($argv[2], ['backlog', 'sparse', 'unmatched'], true)
) {
    throw new \InvalidArgumentException('Usage: php queue-comparison.php CHECKOUT backlog|sparse|unmatched [--trace]');
}
[, $checkout, $scenario] = $argv;
$checkout = realpath($checkout);
require $checkout . '/vendor/autoload.php';
require __DIR__ . '/AsyncProjectionWorkload.php';
$file = new \ReflectionClass(PostgresProjectionImplementation::class)->getFileName();
if (!$file || !str_starts_with(realpath($file), $checkout . '/src/')) {
    throw new \RuntimeException('Projection implementation resolved outside requested checkout.');
}
$trace = isset($argv[3]) ? new SqlTrace() : null;
$config = new Configuration();
if (null !== $trace) {
    $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
}
$db = PostgresConnectionSupport::connection(
    getenv('ULTRA_TEST_POSTGRES_DSN') ?: 'pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test',
    $config,
);
$schema = 'projection_bench_' . bin2hex(random_bytes(8));
$db->executeStatement('CREATE SCHEMA ' . $schema);
try {
    $db->executeStatement('SET search_path TO ' . $schema . ', public');
    $legacy = class_exists(ProjectionRunner::class);
    $usesQueue = $legacy || method_exists(PostgresProjectionImplementation::class, 'createRefreshQueue');
    $tables = [
        PostgresTestSupport::schemaForImplementation('bench_event_', 'query-streams'),
        ...($usesQueue ? [new PostgresAsyncQueueSchema()] : []),
        ...(
            $legacy
                ? [
                    new PostgresProjectionSegmentSchema('bench_proj_'),
                    new PostgresDirtyKeyTrackerSchema('bench_proj_dirty_keys'),
                    new PostgresCoordinatorLeaseSchema('bench_proj_coordinator_lease'),
                ] : [new PostgresCacheRefreshSchema()]
        ),
    ];
    foreach ($tables as $table) {
        foreach ($table->createStatements() as $statement) {
            $db->executeStatement($statement);
        }
    }

    $adapter = getenv('ULTRA_BENCH_DBAL') ?: null;
    $sql = method_exists(PostgresTestSupport::class, 'sql')
        ? ('doctrine' === $adapter ? new DoctrineConnection($db) : PostgresTestSupport::sql($db))
        : null;
    if (
        null !== $adapter
        && $adapter !== ($sql instanceof DoctrineConnection && null !== $sql->pipelineSize ? 'native' : 'doctrine')
    ) {
        throw new \InvalidArgumentException('Use doctrine or, with the Ultra driver and no trace, native.');
    }
    $events = PostgresTestSupport::storeForImplementation($sql ?? $db, 'bench_event_', 'query-streams');
    $normalizer = new UltraNormalizer();
    $workload = new AsyncProjectionWorkload($db, $normalizer, 'mapped', $sql);
    $catalog = new ProjectionCatalog(...$workload->runtimes);
    $projection = $usesQueue
        ? new PostgresProjectionImplementation($db, 'bench_proj_')
        : new PostgresProjectionImplementation(
            method_exists(PostgresProjectionImplementation::class, 'createCache') ? $sql : $db,
        );
    $container = new Container();
    if ($legacy) {
        $queue = new PostgresAsyncQueue($db, new MapperAsyncEnvelopeCodec($normalizer));
        $activator = new class($queue) implements ProjectionActivatorInterface {
            public function __construct(
                private PostgresAsyncQueue $queue,
            ) {}

            public function signalWorkAvailable(): void
            {
                $this->queue->enqueue(
                    new AsyncEnvelope(
                        new WakeReadModelCoordinator(),
                        MessageContext::empty(),
                        AsyncHeaders::empty()->with(AsyncHeaderNames::ROUTE, 'benchmark.maintenance'),
                    ),
                );
            }

            public function activateWorker(string $projectionId, int $bucketFrom, string $workerId): void
            {
                throw new \LogicException('The benchmark requires one local worker.');
            }
        };
        $activity = new ProjectionActivity($projection->createDirtyKeyTracker());
        $leases = $projection->createCoordinatorLease();
        $states = $projection->createStateRepository();
        $tx = new DoctrineTransactionManager($db);
        $runner = new ProjectionRunner($events, $projection->createSegmentRepository(), $tx, $activity, $states);
        foreach ($workload->runtimes as $runtime) {
            $runner->ensureInitialized($runtime);
        }
        $coordinator = new ProjectionCoordinator($catalog, $runner, $activity, $leases, $activator);
        $maintenance = new ReadModelCoordinator(['projections' => new ProjectionMaintenance($coordinator, 32)]);
        $handler = new ReadModelMessageHandler($maintenance);
        $container->set('benchmark.maintenance', $handler->handleWakeReadModelCoordinator(...));
        $recorder = new ProjectionActivityRecorder($catalog, $activity, $leases, $activator);
        $store = new ProjectingEventStore($events, $catalog, $recorder, $tx, $states);
        $worker = new QueueWorker($queue, $container);
    } else {
        if ($usesQueue) {
            $queue = $projection->createRefreshQueue($normalizer);
            $refresh = $projection->createRefresh($queue, $events, $catalog, batchSize: 32);
            $container->set(PostgresProjectionRefresh::ROUTE, $refresh->worker());
            $worker = new QueueWorker($queue, $container);
        } else {
            $refresh = $projection->createRefresh($events, $catalog, batchSize: 32);
            $worker = $refresh->worker();
        }
        foreach ($workload->runtimes as $runtime) {
            $refresh->activate($runtime->projectionId());
        }
        $store = new ProjectingEventStore($events, $refresh);
    }
    $worker->drain();
    $sparse = $scenario === 'sparse';
    $matched = $scenario !== 'unmatched';
    $count = $sparse ? 64 : 512;
    $batches = array_chunk($workload->events($count, $matched), $sparse ? 1 : 16);
    $appendNs = $drainNs = $processed = 0;
    $trace?->clear();
    $append = $store->append(...);
    $drain = $worker->drain(...);
    if (null !== $trace) {
        $append = fn(array $batch) => $trace->during('producer', fn() => $store->append($batch));
        $drain = fn(): int => $trace->during('worker', $worker->drain(...));
    }
    foreach ($batches as $batch) {
        $start = hrtime(true);
        $append($batch);
        $appendNs += hrtime(true) - $start;
        if ($sparse) {
            $start = hrtime(true);
            $processed += $drain();
            $drainNs += hrtime(true) - $start;
        }
    }
    if (!$sparse) {
        $workload->assertUntouched();
        $start = hrtime(true);
        $processed = $drain();
        $drainNs = hrtime(true) - $start;
    }
    $workload->assertReadModels($matched ? $count : 0);
    $calls = [];
    foreach ($trace?->entries() ?? [] as $entry) {
        if ('scenario' !== $entry->phase) {
            $calls[$entry->phase] = ($calls[$entry->phase] ?? 0) + 1;
        }
    }
    echo
        json_encode([
            'runtime' => $legacy ? 'coordination' : 'cache_refresh',
            'scenario' => $scenario,
            'adapter' => $sql instanceof DoctrineConnection && null !== $sql->pipelineSize ? 'native' : 'doctrine',
            'append_ms' => $appendNs / 1e6,
            'drain_ms' => $drainNs / 1e6,
            $usesQueue ? 'messages' : 'refresh_batches' => $processed,
            ...($trace === null ? [] : ['postgres_calls' => $calls]),
        ], JSON_THROW_ON_ERROR),
        PHP_EOL;
} finally {
    PostgresConnectionSupport::resetSharedConnection($db);
    $db->executeStatement('DROP SCHEMA ' . $schema . ' CASCADE');
    $db->close();
}
