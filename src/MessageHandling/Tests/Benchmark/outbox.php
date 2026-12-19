<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests\Benchmark;

use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\Tests\Support\QueueMessage;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Messages\MessageTypeMap;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (!$dsn) {
    throw new \InvalidArgumentException('Set ULTRA_TEST_POSTGRES_DSN to an ultra-pgsql:// test database.');
}
$owner = PostgresConnectionSupport::connection($dsn);
$native = PostgresTestSupport::sql($owner);
if (!$native instanceof NativeConnection) {
    throw new \InvalidArgumentException('The comparison requires the Ultra PostgreSQL driver.');
}
$adapters = ['doctrine' => new DoctrineConnection($owner), 'native' => $native];
$codec = new MapperAsyncEnvelopeCodec(
    new UltraNormalizer(),
    new MessageTypeMap(['test.message' => QueueMessage::class]),
);
$prefix = PostgresTestSupport::uniquePrefix();
$schema = new PostgresAsyncQueueSchema($prefix);
$table = $schema->messagesTable();
try {
    foreach ($schema->createStatements() as $statement) {
        $native->execute($statement);
    }
    foreach ([1, 16, 128] as $size) {
        $samples = [];
        for ($round = 0; $round <= 20; ++$round) {
            foreach (0 === ($round % 2) ? $adapters : array_reverse($adapters) as $name => $db) {
                $outbox = new AsyncQueueUnitOfWork(new PostgresAsyncQueue($db, $codec, tablePrefix: $prefix));
                $work = new UnitOfWork([$outbox], $db->transactions());
                $ids = [];
                for ($i = 0; $i < $size; ++$i) {
                    $ids[] = $outbox->enqueue(
                        new AsyncEnvelope(new QueueMessage((string) $i), MessageContext::empty()),
                    )->value;
                }
                $start = hrtime(true);
                $work->flush();
                $elapsed = (hrtime(true) - $start) / 1e6;
                $rows = $db->query("SELECT id FROM {$table} ORDER BY enqueue_position")->await()->fetchAllNumeric();
                if ($ids !== array_column($rows, 0)) {
                    throw new \RuntimeException('Unexpected outbox contents or order.');
                }
                $db->execute("DELETE FROM {$table}");
                if ($round > 0) {
                    $samples[$name][] = $elapsed;
                }
            }
        }
        foreach ($samples as $name => $times) {
            sort($times);
            echo
                json_encode([
                    'adapter' => $name,
                    'messages' => $size,
                    'median_ms' => ($times[9] + $times[10]) / 2,
                    'p95_ms' => $times[18],
                ], JSON_THROW_ON_ERROR),
                PHP_EOL;
        }
    }
} finally {
    foreach ($schema->dropStatements() as $statement) {
        $native->execute($statement);
    }
}
