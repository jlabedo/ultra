<?php

declare(strict_types=1);

fprintf(
    STDERR,
    "PHP %s %s %s, CLI OPcache %s, JIT %s\n",
    PHP_VERSION,
    PHP_OS,
    php_uname('m'),
    ini_get('opcache.enable_cli') ? 'on' : 'off',
    ini_get('opcache.jit') ?: 'off',
);

/**
 * @param array<string, Closure> $subjects
 * @return array<string, list<float>> Nanoseconds per unit in round order.
 */
function timeSubjects(int $units, int $revs, array $subjects): array
{
    $names = array_keys($subjects);
    $samples = [];
    for ($round = -2; $round < 15; ++$round) {
        foreach ($names as $name) {
            $run = $subjects[$name];
            $start = hrtime(true);
            for ($i = 0; $i < $revs; ++$i) {
                $run();
            }
            $elapsed = hrtime(true) - $start;
            if ($round >= 0) {
                $samples[$name][] = $elapsed / ($revs * $units);
            }
        }
        $names[] = array_shift($names);
    }
    return $samples;
}

/**
 * Each subject processes the same complete fixture. Rotate the first subject
 * every round, discard warmups and keep the raw timings for paired comparisons.
 *
 * @param array<string, Closure> $subjects
 */
function compare(string $group, int $units, int $revs, mixed $expected, array $subjects): void
{
    foreach ($subjects as $name => $run) {
        if ($run() !== $expected) {
            throw new RuntimeException("Unexpected result from {$group}/{$name}");
        }
    }

    $samples = timeSubjects($units, $revs, $subjects);
    foreach ($samples as $name => $times) {
        $sorted = $times;
        sort($sorted);
        printf(
            "%s\t%d\t%s\t%.2f\t%.2f\t%.2f\t%s\n",
            $group,
            $units,
            $name,
            $sorted[7],
            $sorted[1],
            $sorted[13],
            implode(',', array_map(static fn(float $ns): string => sprintf('%.2f', $ns), $times)),
        );
    }
}
