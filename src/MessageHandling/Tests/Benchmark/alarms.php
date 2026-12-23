<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests\Benchmark;

use Doctrine\DBAL\Configuration;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\ScheduledQueueUnitOfWork;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\Tests\Support\QueueFixture;
use Ultra\MessageHandling\Tests\Support\QueueMessage;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN') ?: throw new \RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.');
$size = (int) ($argv[1] ?? 100);
$iterations = (int) ($argv[2] ?? 7);
if ($size < 1 || $iterations < 1 || 0 === ($iterations % 2)) {
    throw new \InvalidArgumentException('Use a positive batch size and a positive odd sample count.');
}

$trace = in_array('--trace', $argv, true) ? new SqlTrace() : null;
$config = new Configuration();
if (null !== $trace) {
    $config->setMiddlewares([new SqlTraceMiddleware($trace)]);
}
$db = PostgresConnectionSupport::connection($dsn, $config);
$fixture = new QueueFixture(new StatickClock(new \DateTimeImmutable('2026-01-01T00:00:00Z')), $db);
$table = $fixture->tablePrefix . 'messages';
$buffer = new ScheduledQueueUnitOfWork($fixture->queue);
$work = new UnitOfWork([$buffer], new DbalTransactionManager($db));
$deadline = $fixture->clock->instant()->add(Duration::minutes(30));
$envelope = new AsyncEnvelope(new QueueMessage('alarm'), MessageContext::empty());
$cases = ['unkeyed', 'keyed', 'replace', 'cancel'];
$samples = [];
try {
    for ($round = 0; $round <= $iterations; ++$round) {
        foreach ($cases as $case) {
            $db->executeStatement("TRUNCATE TABLE {$table}");
            if ('replace' === $case || 'cancel' === $case) {
                for ($i = 0; $i < $size; ++$i) {
                    $buffer->enqueue($envelope, new AsyncEnqueueOptions(key: "alarm-{$i}"));
                }
                $work->flush();
                if ($fixture->count() !== $size) {
                    throw new \RuntimeException('Invalid seed batch.');
                }
            }

            $expected = [];
            for ($i = 0; $i < $size; ++$i) {
                if ('cancel' === $case) {
                    $buffer->cancel("alarm-{$i}");
                    continue;
                }
                $key = 'unkeyed' === $case ? null : "alarm-{$i}";
                $id = $buffer->enqueue(
                    $envelope,
                    new AsyncEnqueueOptions(availableAt: $deadline, key: $key, replace: 'replace' === $case),
                );
                $expected[$id->value] = $key;
            }

            $trace?->clear();
            $start = hrtime(true);
            $work->flush();
            $elapsed = (hrtime(true) - $start) / 1e6;
            $statements = array_filter($trace?->entries() ?? [], static fn($e) => 'prepare' !== $e->operation);
            $actual = $db->fetchAllKeyValue("SELECT id, schedule_key FROM {$table} ORDER BY enqueue_position");
            if ($actual !== $expected || $work->hasPendingChanges() || $db->isTransactionActive()) {
                throw new \RuntimeException("Invalid {$case} batch.");
            }
            if ($round > 0) {
                $samples[$case][] = null === $trace ? $elapsed : count($statements);
            }
        }
        $cases[] = array_shift($cases);
    }
    foreach ($samples as $case => $values) {
        sort($values);
        printf(
            "%s n=%d median=%.3f %s samples=%s\n",
            $case,
            $size,
            $values[intdiv($iterations, 2)],
            null === $trace ? 'ms' : 'driver calls',
            json_encode($values, JSON_THROW_ON_ERROR),
        );
    }
} finally {
    $fixture->close();
    $db->close();
}
