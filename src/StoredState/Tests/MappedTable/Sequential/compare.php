<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Sequential;

use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\Testing\PostgresConnectionSupport;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN') ?: 'pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test';
$db = PostgresConnectionSupport::connection($dsn);
$reference = new SequentialPostgres($db);
$export = in_array('--export', $argv, true);
$candidates = $export
    ? []
    : [
        'postgres' => new BatchedReplay($db, singleWriter: in_array('--single-writer', $argv, true)),
        'memory' => new BatchedReplay(new InMemoryRowDatabase()),
    ];
$differences = array_fill_keys(array_keys($candidates), 0);
$count = 0;
foreach (Scenarios::all() as $name => $scenario) {
    ++$count;
    [$seed, $steps] = $scenario;
    $expected = $reference->run($seed, $steps);
    if ($export) {
        $mergeWrites = $scenario['mergeWrites'] ?? true;
        echo
            json_encode(
                compact('name', 'seed', 'steps', 'mergeWrites', 'expected'),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ) . "\n";
        continue;
    }
    foreach ($candidates as $backend => $candidate) {
        $actual = $candidate->run(...$scenario);
        if ($reference->matches($expected, $actual)) {
            continue;
        }
        ++$differences[$backend];
        echo
            json_encode(
                compact('backend', 'name', 'expected', 'actual'),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ) . "\n";
    }
}
foreach ($differences as $backend => $failed) {
    fprintf(STDERR, "%s: %d differences in %d scenarios\n", $backend, $failed, $count);
}
exit(array_sum($differences) > 0 ? 1 : 0);
