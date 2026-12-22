<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Sequential;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\Testing\PostgresConnectionSupport;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class BatchedReplayTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_one_flush_matches_the_ordered_sql_instructions(bool $singleWriter): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run PostgreSQL comparisons.');
        }
        $db = PostgresConnectionSupport::connection($dsn);
        try {
            $reference = new SequentialPostgres($db);
            $backends = ['postgres' => new BatchedReplay($db, $singleWriter)];
            if (!$singleWriter) {
                $backends['memory'] = new BatchedReplay(new InMemoryRowDatabase());
            }
            foreach (Scenarios::all() as $name => $scenario) {
                [$seed, $steps] = $scenario;
                $expected = $reference->run($seed, $steps);
                foreach ($backends as $backend => $candidate) {
                    $actual = $candidate->run(...$scenario);
                    self::assertTrue(
                        $reference->matches($expected, $actual),
                        json_encode(compact('name', 'backend', 'steps', 'expected', 'actual'), JSON_THROW_ON_ERROR),
                    );
                }
            }
        } finally {
            $db->close();
        }
    }

    public function test_ordered_edits_and_transactional_rollback_match_postgres_on_both_backends(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run PostgreSQL comparisons.');
        }
        $db = PostgresConnectionSupport::connection($dsn);
        try {
            $reference = new SequentialPostgres($db);
            $backends = [
                'postgres' => new BatchedReplay($db),
                'memory' => new BatchedReplay(new InMemoryRowDatabase()),
            ];
            $key = ['one', 'a'];
            $seed = [['owner' => 'one', 'id' => 'a', 'units' => 1, 'payload' => ['x', null, 'x']]];
            $edits = [
                ['increment', $key, 1],
                ['update', $key, ['status' => 'seen'], ['units', 'atLeast', 2]],
                ['increment', $key, -1, ['status', 'equals', null]],
                ['append', $key, 'x'],
                ['remove', $key, 'x'],
                ['add', $key, 'x'],
            ];
            foreach ($edits as $first) {
                foreach ($edits as $second) {
                    $steps = [$first, $second];
                    $expected = $reference->run($seed, $steps);
                    self::assertNull($expected['error']);
                    foreach ($backends as $name => $backend) {
                        $result = $backend->run($seed, $steps);
                        self::assertTrue(
                            $reference->matches($expected, $result),
                            json_encode([$name, $steps, $expected, $result], JSON_THROW_ON_ERROR),
                        );
                    }
                }
            }

            $steps = [
                ['insert', ['one', '0'], ['units' => 2]],
                ['insert', $key, ['units' => 3]],
            ];
            $expected = $reference->run($seed, $steps);
            self::assertSame('23505', $expected['error']);
            self::assertCount(1, $expected['rows']);
            foreach ($backends as $name => $backend) {
                self::assertTrue($reference->matches($expected, $backend->run($seed, $steps)), $name);
            }
        } finally {
            $db->close();
        }
    }
}
