<?php

declare(strict_types=1);

use Ultra\Postgres\Internal\Parameters;
use Ultra\Postgres\Internal\Session;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres\Internal\Wire;
use Ultra\Postgres\PostgresException;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Measure protocol boundaries independently of DBAL future resolution.
// Each command returns exactly one non-null text value.
$dsn = getenv('ULTRA_TEST_POSTGRES_DSN') ?: throw new RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.');
$options = Startup::options($dsn);
$wire = new Wire($options, 30);
Startup::authenticate($wire, $options, $options['user'] ?? get_current_user(), $options['password'] ?? '');
$session = new Session($wire);
$samples = filter_var($argv[1] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (false === $samples) {
    throw new InvalidArgumentException('Expected a positive sample count.');
}

$latency = 'latency' === ($argv[2] ?? null);
$modes = ['group', 'progressive', 'flush-first', 'flush-all'];
if ($latency) {
    $modes[] = 'sync-all';
    $modes[] = 'sync-packed';
    $modes[] = 'group-packed';
    $modes[] = 'serial';
}

/**
 * @param list<string> $requests
 * @param list<string> $expected
 * @return array{float, float} First value and full drain in milliseconds.
 */
function measure_pipeline(Wire $wire, array $requests, array $expected, string $mode, int $work): array
{
    $rows = [];
    $completed = 0;
    $first = null;
    $serial = 'serial' === $mode;
    $independent = $serial || 'sync-all' === $mode || 'sync-packed' === $mode;
    $remaining = $independent ? count($expected) : 1;
    $last = count($requests) - 1;
    $firstMessage = $independent || 'group' === $mode || 'group-packed' === $mode ? 'Z' : 'C';
    $start = hrtime(true);
    if ($serial) {
        $wire->submit($requests[0], first: true, last: true);
    } else {
        foreach ($requests as $index => $request) {
            $wire->submit(
                $request,
                first: 0 === $index,
                last: ($independent || 'group-packed' === $mode) && $index === $last,
            );
        }
        if (!$independent && 'group-packed' !== $mode) {
            $wire->submit(Session::SYNC, first: false, last: true);
        }
    }

    do {
        $body = $wire->read();
        switch ($wire->type) {
            case 'D':
                $rows[] = $body;
                break;
            case 'C':
                ++$completed;
                break;
            case 'Z':
                if ('I' !== $body) {
                    throw new RuntimeException('Unexpected transaction state.');
                }
                --$remaining;
                break;
            case 'E':
                throw PostgresException::server($body);
        }
        if (null === $first && $firstMessage === $wire->type) {
            $first = hrtime(true);
            if (0 !== $work) {
                usleep($work);
            }
        }
        if ($serial && 'Z' === $wire->type && $remaining > 0) {
            $wire->submit($requests[$completed], first: true, last: true);
        }
    } while ($remaining > 0);
    $end = hrtime(true);
    if ('I' !== $body || $completed !== count($expected) || $rows !== $expected) {
        throw new RuntimeException('Unexpected transaction state, command count or DataRow payload.');
    }

    return [($first - $start) / 1e6, ($end - $start) / 1e6];
}

/** @param list<float> $values */
function percentile(array $values, float $fraction): float
{
    sort($values, SORT_NUMERIC);
    return $values[(int) ceil($fraction * count($values)) - 1];
}

printf(
    "PHP %s | PostgreSQL %s | %d samples per mode after 8 warm-ups | ms\n",
    PHP_VERSION,
    $session->parameters['server_version'],
    $samples,
);
printf("%-18s %-14s %10s %10s %10s %10s\n", 'workload', 'mode', 'first p50', 'first p95', 'total p50', 'total p95');
$flush = Wire::frame('H', '');
$cases = $latency
    ? [
        ['probe',       1,  8, false, 0],
        ['small',       64, 8, false, 0],
        ['writes',      16, 8, false, 0],
        ['slow-second', 2,  8, true,  0],
    ] : [
        // Name, commands, bytes per row, server delay on query 2, client pause after the first result.
        ['pair',        2,  8,    false, 0],
        ['small',       64, 8,    false, 0],
        ['large',       64, 4096, false, 0],
        ['slow-second', 2,  8,    true,  0],
        ['overlap',     2,  8,    true,  5_000],
    ];
foreach ($cases as [$name, $count, $bytes, $slow, $work]) {
    $variants = 'probe' === $name ? ['serial'] : $modes;
    $expected = $requests = $times = [];
    for ($i = 0; $i < $count; ++$i) {
        $value = str_pad((string) $i, $bytes, 'x');
        $expected[] = pack('nN', 1, $bytes) . $value;
        $sql = 'SELECT ?::text' . ($slow && 1 === $i ? ' FROM pg_sleep(0.010)' : '');
        if ('writes' === $name) {
            $sql = 'UPDATE latency_writes SET n = n + 1 WHERE id = ? RETURNING id';
        }
        $request = Parameters::parse($sql)->anonymous([$value], pipeline: true);
        $requests['group'][] = $request;
        $requests['progressive'][] = $request;
        $requests['flush-first'][] = 0 === $i ? $request . $flush : $request;
        $requests['flush-all'][] = $request . $flush;
        $requests['sync-all'][] = $requests['serial'][] = $request . Session::SYNC;
    }
    $requests['sync-packed'] = [implode('', $requests['sync-all'])];
    $requests['group-packed'] = [implode('', $requests['group']) . Session::SYNC];
    for ($round = 0; $round < (8 + $samples); ++$round) {
        foreach (array_keys($variants) as $index) {
            $mode = $variants[($round + $index) % count($variants)];
            $time = measure_pipeline($wire, $requests[$mode], $expected, $mode, $work);
            if ($round >= 8) {
                $times[$mode][] = $time;
            }
        }
    }
    if ('writes' === $name) {
        $expectedCount = (8 + $samples) * count($variants);
        $check = $session->run(Wire::frame('Q', "SELECT count(*) FROM latency_writes WHERE n = $expectedCount\0"));
        if ($count !== new Ultra\Postgres\Result($check)->fetchColumn()) {
            throw new RuntimeException('Unexpected number of committed updates.');
        }
    }
    foreach ($variants as $mode) {
        $first = array_column($times[$mode], 0);
        $total = array_column($times[$mode], 1);
        printf(
            "%-18s %-14s %10.3f %10.3f %10.3f %10.3f\n",
            $name,
            $mode,
            percentile($first, 0.5),
            percentile($first, 0.95),
            percentile($total, 0.5),
            percentile($total, 0.95),
        );
    }
}
