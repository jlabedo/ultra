<?php

declare(strict_types=1);

use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\UnitOfWork\UnitOfWork;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$respondents = (int) ($argv[1] ?? 10_000);
if ($respondents < 2) {
    throw new InvalidArgumentException('Use at least two respondents.');
}
$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new RuntimeException('Set ULTRA_TEST_POSTGRES_DSN.');
}
$db = PostgresConnectionSupport::connection($dsn);
$sqlConnection = PostgresTestSupport::sql($db);
$prefix = PostgresTestSupport::uniquePrefix();
$storage = new PostgresPersonalDataStorage($sqlConnection, $prefix);
$data = new PersonalData($storage);
$work = new UnitOfWork([$data], $sqlConnection->transactions());

try {
    foreach ($storage::createStatements($prefix) as $sql) {
        $db->executeStatement($sql);
    }

    $start = hrtime(true);
    for ($offset = 0; $offset < $respondents; $offset += 500) {
        $end = min($respondents, $offset + 500);
        for ($i = $offset; $i < $end; ++$i) {
            $subject = new Subject('respondent', (string) $i);
            foreach (['packaging', 'support'] as $topic) {
                $data->record($subject, 'feedback', [
                    'contact' => ['name' => "Customer {$i}", 'email' => "customer{$i}@example.test"],
                    'answers' => [
                        'topics' => ['delivery', $topic],
                        'comment' => "Follow up on {$topic} for order {$i}.",
                    ],
                ]);
            }
        }
        $work->flush();
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    printf(
        "%d responses. Write %.1f ms, records table %d bytes, payloads %d bytes\n",
        2 * $respondents,
        $elapsed,
        $db->fetchOne("SELECT pg_relation_size('{$prefix}records')"),
        $db->fetchOne("SELECT sum(pg_column_size(payload)) FROM {$prefix}records"),
    );

    // Each submission counts, including earlier submissions by the same respondent.
    $verify = static function (int $people) use ($db, $prefix): void {
        $start = hrtime(true);
        $counts = $db->fetchAllKeyValue(<<<SQL
            SELECT picked.topic, count(*)
            FROM {$prefix}records r
            CROSS JOIN LATERAL jsonb_array_elements_text(r.payload #> '{answers,topics}') AS picked(topic)
            WHERE r.category = 'feedback'
            GROUP BY picked.topic ORDER BY picked.topic
            SQL);
        $elapsed = (hrtime(true) - $start) / 1e6;
        $counts = array_map('intval', $counts);
        if (['delivery' => 2 * $people, 'packaging' => $people, 'support' => $people] !== $counts) {
            throw new RuntimeException('Unexpected topic counts.');
        }
        printf("Topics %s in %.2f ms\n", json_encode($counts, JSON_THROW_ON_ERROR), $elapsed);
    };
    $verify($respondents);
    $work->run(fn() => $data->erase(new Subject('respondent', '0'), 'feedback'));
    $verify($respondents - 1);
} finally {
    $db->executeStatement("DROP TABLE IF EXISTS {$prefix}records, {$prefix}subjects");
}
