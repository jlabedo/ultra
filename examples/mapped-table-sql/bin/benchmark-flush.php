#!/usr/bin/env php
<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedRowSetDefinition;
use Ultra\MappedTable\MappedTablePolicy;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceEntry;
use Ultra\Testing\SqlTraceMiddleware;

require dirname(__DIR__) . '/bootstrap.php';

/** @return array{MappedRowSet, MappedTableUnitOfWork} */
function create_fixture(Connection $connection): array
{
    $connection->executeStatement('SET search_path TO pg_temp');
    $connection->executeStatement('CREATE TEMP TABLE mapped_flush_bench (id TEXT PRIMARY KEY, status TEXT, note TEXT)');
    $adapter = new PostgresMappedTableAdapter($connection, tablePolicies: [
        'mapped_flush_bench' => new MappedTablePolicy(allowAbsentObservations: true),
    ]);
    $rows = $adapter->compileRowSet(new MappedRowSetDefinition(
        table: 'mapped_flush_bench',
        columns: ['id', 'status', 'note'],
        primaryKey: ['id'],
        nullable: ['status', 'note'],
    ))();

    return [$rows, new MappedTableUnitOfWork(['mapped_flush_bench' => $rows], $adapter)];
}

function prepare_fixture(Connection $connection, string $workload, int $size): void
{
    $connection->executeStatement('TRUNCATE mapped_flush_bench');
    if ('insert' !== $workload) {
        $connection->executeStatement(
            "INSERT INTO mapped_flush_bench (id, status) SELECT lpad(id::text, ?::int, '0'), 'pending' FROM generate_series(1, ?::int) AS id",
            [strlen((string) $size), $size],
        );
    }
    // PostgreSQL's autovacuum daemon cannot analyze temporary tables.
    $connection->executeStatement('ANALYZE mapped_flush_bench');
}

function sample_flush(
    Connection $connection,
    MappedRowSet $rows,
    MappedTableUnitOfWork $unitOfWork,
    string $workload,
    int $size,
    ?SqlTrace $trace = null,
): float {
    // Padded keys keep the alternating column sets in key order in the flush plan.
    $keyWidth = strlen((string) $size);
    for ($row = 1; $row <= $size; ++$row) {
        if ('checks' === $workload && 0 === ($row % 2)) {
            $rows->withKey('missing-' . $row)->expectAbsent();
            continue;
        }

        $update = $rows->withKey(str_pad((string) $row, $keyWidth, '0', STR_PAD_LEFT));
        match ($workload) {
            'update' => $update->expectColumnValue('status', 'pending')->setColumn('status', 'paid'),
            'update-alternating' => $update->expectColumnValue('status', 'pending')->setColumn(
                0 === ($row % 2) ? 'status' : 'note',
                'paid',
            ),
            'delete' => $update->expectColumnValue('status', 'pending')->delete(),
            'checks' => $update->expectColumnValue('status', 'pending'),
            'insert' => $update->insert()->setColumn('status', 'pending'),
        };
    }

    $connection->beginTransaction();
    try {
        $trace?->clear();
        $start = hrtime(true);
        $unitOfWork->flush();

        return (hrtime(true) - $start) / 1_000_000;
    } finally {
        $connection->rollBack();
    }
}

$workloads = ['update', 'update-alternating', 'delete', 'checks', 'insert'];
new SingleCommandApplication()
    ->setName('MappedTable PostgreSQL flush benchmark')
    ->addArgument('workload', InputArgument::IS_ARRAY, 'Workloads: ' . implode(', ', $workloads))
    ->addOption('dsn', null, InputOption::VALUE_REQUIRED, 'PostgreSQL URL; defaults to ULTRA_TEST_POSTGRES_DSN')
    ->addOption('rows', null, InputOption::VALUE_REQUIRED, 'Comma-separated flush sizes', '1,10,100,1000')
    ->addOption('samples', null, InputOption::VALUE_REQUIRED, 'Timed flushes after five warm-ups', '21')
    ->setCode(static function (InputInterface $input, OutputInterface $output) use ($workloads): int {
        $dsn = $input->getOption('dsn') ?? getenv('ULTRA_TEST_POSTGRES_DSN');
        if (!is_string($dsn) || '' === $dsn) {
            throw new InvalidArgumentException('Set ULTRA_TEST_POSTGRES_DSN or pass --dsn with a PostgreSQL URL.');
        }
        $workloadArgument = $input->getArgument('workload');
        $selection = [] === $workloadArgument ? $workloads : $workloadArgument;
        if ([] !== array_diff($selection, $workloads)) {
            throw new InvalidArgumentException('Select workloads from ' . implode(', ', $workloads) . '.');
        }
        $positiveInteger = static fn(mixed $value): int|false => filter_var($value, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1,
        ]]);
        $sizes = array_map($positiveInteger, explode(',', (string) $input->getOption('rows')));
        $samples = $positiveInteger($input->getOption('samples'));
        if (false === $samples || in_array(false, $sizes, true)) {
            throw new InvalidArgumentException('The --rows and --samples values must contain positive integers.');
        }

        $trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $timed = PostgresConnectionSupport::connection($dsn);
        $counted = PostgresConnectionSupport::connection($dsn, $configuration);
        try {
            [$timedRows, $timedUnitOfWork] = create_fixture($timed);
            [$countedRows, $countedUnitOfWork] = create_fixture($counted);
            $output->writeln(sprintf(
                'PostgreSQL %s | PHP %s | DBAL %s (%s) | %d samples after 5 warm-ups',
                $timed->fetchOne('SHOW server_version'),
                PHP_VERSION,
                InstalledVersions::getPrettyVersion('doctrine/dbal'),
                $timed->getParams()['driver'],
                $samples,
            ));
            $output->writeln('workload            rows    SQL    median ms         rows/s');
            foreach ($selection as $workload) {
                foreach ($sizes as $size) {
                    prepare_fixture($timed, $workload, $size);
                    prepare_fixture($counted, $workload, $size);
                    sample_flush($counted, $countedRows, $countedUnitOfWork, $workload, $size, $trace);
                    $statements = count(array_filter(
                        $trace->entries(),
                        static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
                    ));

                    $durations = [];
                    for ($iteration = -5; $iteration < $samples; ++$iteration) {
                        $elapsed = sample_flush($timed, $timedRows, $timedUnitOfWork, $workload, $size);
                        if ($iteration >= 0) {
                            $durations[] = $elapsed;
                        }
                    }
                    sort($durations, SORT_NUMERIC);
                    $median = ($durations[intdiv($samples - 1, 2)] + $durations[intdiv($samples, 2)]) / 2;
                    $output->writeln(sprintf(
                        '%-18s %5d %6d %12.3f %14.0f',
                        $workload,
                        $size,
                        $statements,
                        $median,
                        (1000 * $size) / $median,
                    ));
                }
            }
        } finally {
            $timed->close();
            $counted->close();
        }

        return 0;
    })
    ->run();
