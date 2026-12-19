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
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowMapping;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceEntry;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

require dirname(__DIR__) . '/bootstrap.php';

const OWNER_WORKLOADS = ['reconcile-owners', 'owner-memberships'];

/** @return array{MappedRowSet, MappedTableUnitOfWork} */
function create_fixture(
    Connection $connection,
    bool $owned,
    bool $pipeline = false,
    int $pipelineSize = PostgresMappedTableAdapter::DEFAULT_PIPELINE_SIZE,
): array {
    $connection->executeStatement('SET search_path TO pg_temp');
    $table = $owned ? 'mapped_flush_owned_bench' : 'mapped_flush_bench';
    $connection->executeStatement(
        $owned
            ? 'CREATE TEMP TABLE mapped_flush_owned_bench (owner TEXT, id TEXT, status TEXT, note TEXT, PRIMARY KEY (owner, id))'
            : 'CREATE TEMP TABLE mapped_flush_bench (id TEXT PRIMARY KEY, status TEXT, note TEXT)',
    );
    $adapter = new PostgresMappedTableAdapter(
        $connection,
        pipeline: $pipeline,
        pipelineSize: $pipelineSize,
    );
    $rows = $adapter->compileRowSet(new TableDefinition(
        $table,
        columns: [
            ...($owned ? [new ColumnDefinition('owner', type: 'text')] : []),
            new ColumnDefinition('id', type: 'text'),
            new ColumnDefinition('status', type: 'text', nullable: true),
            new ColumnDefinition('note', type: 'text', nullable: true),
        ],
        primaryKey: $owned ? ['owner', 'id'] : ['id'],
        attributes: [$owned ? new RowMapping(ownerColumns: ['owner']) : new RowMapping(protectAbsentKeys: true)],
    ))();

    return [$rows, new MappedTableUnitOfWork([$table => $rows], $adapter)];
}

function prepare_fixture(Connection $connection, string $workload, int $size): void
{
    $owned = in_array($workload, OWNER_WORKLOADS, true);
    $table = $owned ? 'mapped_flush_owned_bench' : 'mapped_flush_bench';
    $connection->executeStatement('TRUNCATE ' . $table);
    if ($owned) {
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO mapped_flush_owned_bench (owner, id, status)
                SELECT lpad(owner::text, ?::int, '0'), id::text, 'pending'
                FROM generate_series(1, ?::int) AS owners(owner) CROSS JOIN generate_series(1, 2) AS items(id)
                SQL,
            [strlen((string) $size), $size],
        );
    } elseif (!in_array($workload, ['insert', 'insert-alternating', 'guard-locks'], true)) {
        $connection->executeStatement(
            "INSERT INTO mapped_flush_bench (id, status) SELECT lpad(id::text, ?::int, '0'), 'pending' FROM generate_series(1, ?::int) AS id",
            [strlen((string) $size), $size],
        );
    }
    // PostgreSQL's autovacuum daemon cannot analyze temporary tables.
    $connection->executeStatement('ANALYZE ' . $table);
}

function sample_flush(
    Connection $connection,
    MappedRowSet $rows,
    MappedTableUnitOfWork $unitOfWork,
    string $workload,
    int $size,
    ?SqlTrace $trace = null,
    ?int $conflictAt = null,
): float {
    // Padded keys keep the alternating column sets in key order in the flush plan.
    $keyWidth = strlen((string) $size);
    for ($row = 1; $row <= $size; ++$row) {
        $key = str_pad((string) $row, $keyWidth, '0', STR_PAD_LEFT);
        if ('reconcile-owners' === $workload) {
            $rows->reconcileForOwner(
                ['owner' => $key],
                0 === ($row % 2) ? [] : [new MappedRow(['owner' => $key, 'id' => '1'], [])],
            );
            continue;
        }
        if ('owner-memberships' === $workload) {
            $rows->expectSameRowKeysForOwner(['owner' => $key], [
                ['owner' => $key, 'id' => '1'],
                ['owner' => $key, 'id' => '2'],
            ]);
            continue;
        }
        if ('guard-locks' === $workload) {
            $unitOfWork->lockRow('mapped_flush_bench', new MappedKey(['id' => $key]));
            continue;
        }
        if ('checks' === $workload && 0 === ($row % 2)) {
            $rows->withKey('missing-' . $row)->expectAbsent();
            continue;
        }

        $update = $rows->withKey($key);
        match ($workload) {
            'update' => $update->expectColumnValue('status', 'pending')->setColumn('status', 'paid'),
            'update-optional' => $update->updateIfPresent()->setColumn(0 === ($row % 2) ? 'status' : 'note', 'paid'),
            'update-alternating' => $update
                ->expectColumnValue('status', $row === $conflictAt ? 'stale' : 'pending')
                ->setColumn(0 === ($row % 2) ? 'status' : 'note', 'paid'),
            'delete' => $update->expectColumnValue('status', 'pending')->delete(),
            'delete-mixed' => match ($row % 3) {
                0 => $update->delete(),
                1 => $update->expectColumnValue('status', 'pending')->delete(),
                2 => $update->expectColumnValue('note', null)->delete(),
            },
            'checks' => $update->expectColumnValue('status', 'pending'),
            'insert' => $update->insert()->setColumn('status', 'pending'),
            'insert-alternating' => $update->insert()->setColumn(0 === ($row % 2) ? 'status' : 'note', 'pending'),
        };
    }

    $connection->beginTransaction();
    try {
        $trace?->clear();
        $start = hrtime(true);
        $unitOfWork->flush();
        $elapsed = (hrtime(true) - $start) / 1_000_000;
        if (null !== $conflictAt) {
            throw new RuntimeException('Expected an optimistic conflict.');
        }
        if (in_array($workload, ['update-optional', 'update-alternating'], true) && null === $trace) {
            $updated = $connection->fetchOne(
                "SELECT count(*) FROM mapped_flush_bench WHERE CASE WHEN id::integer % 2 = 0 THEN status ELSE note END = 'paid'",
            );
            if ((int) $updated !== $size) {
                throw new RuntimeException('Missing alternating updates.');
            }
        }
    } catch (ConcurrencyException $conflict) {
        $elapsed = (hrtime(true) - $start) / 1_000_000;
        $unitOfWork->clear();
        $id = str_pad((string) $conflictAt, $keyWidth, '0', STR_PAD_LEFT);
        if (null === $conflictAt || !str_contains($conflict->getMessage(), (string) new MappedKey(['id' => $id]))) {
            throw $conflict;
        }
    } finally {
        $connection->rollBack();
    }

    if (null !== $conflictAt && null === $trace) {
        $untouched = $connection->fetchOne(
            "SELECT count(*) FROM mapped_flush_bench WHERE status = 'pending' AND note IS NULL",
        );
        if ((int) $untouched !== $size) {
            throw new RuntimeException('Partial changes after caller rollback.');
        }
    }

    return $elapsed;
}

$workloads = [
    'update',
    'update-alternating',
    'update-optional',
    'delete',
    'delete-mixed',
    'checks',
    'insert',
    'insert-alternating',
    'reconcile-owners',
    'owner-memberships',
    'guard-locks',
];
new SingleCommandApplication()
    ->setName('MappedTable PostgreSQL flush benchmark')
    ->addArgument('workload', InputArgument::IS_ARRAY, 'Workloads: ' . implode(', ', $workloads))
    ->addOption('dsn', null, InputOption::VALUE_REQUIRED, 'PostgreSQL URL; defaults to ULTRA_TEST_POSTGRES_DSN')
    ->addOption(
        'rows',
        null,
        InputOption::VALUE_REQUIRED,
        'Comma-separated flush sizes in rows, owners or locks',
        '1,10,100,1000',
    )
    ->addOption('pipeline', null, InputOption::VALUE_NONE, 'Time pipelined flushes with the Ultra PostgreSQL driver')
    ->addOption(
        'pipeline-size',
        null,
        InputOption::VALUE_REQUIRED,
        'Enable the pipeline and limit the number of commands sent before PHP validation',
    )
    ->addOption('conflict-at', null, InputOption::VALUE_REQUIRED, 'Fail update-alternating at this 1-based position')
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

        $limit = $input->getOption('pipeline-size');
        $pipeline = null !== $limit || $input->getOption('pipeline');
        $pipelineSize = null === $limit ? PostgresMappedTableAdapter::DEFAULT_PIPELINE_SIZE : $positiveInteger($limit);
        if (false === $pipelineSize) {
            throw new InvalidArgumentException('The --pipeline-size value must be a positive integer.');
        }
        $position = $input->getOption('conflict-at');
        $conflictAt = null === $position ? null : $positiveInteger($position);
        if (
            null !== $conflictAt
            && (['update-alternating'] !== $selection || false === $conflictAt || $conflictAt > min($sizes))
        ) {
            throw new InvalidArgumentException(
                'Use --conflict-at with update-alternating and a position within every flush.',
            );
        }
        $trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $timed = PostgresConnectionSupport::connection($dsn);
        $counted = PostgresConnectionSupport::connection($dsn, $configuration);
        try {
            $timedFixtures = [];
            $countedFixtures = [];
            $output->writeln(sprintf(
                'PostgreSQL %s | PHP %s | DBAL %s (%s) | %d samples after 5 warm-ups',
                $timed->fetchOne('SHOW server_version'),
                PHP_VERSION,
                InstalledVersions::getPrettyVersion('doctrine/dbal'),
                PostgresConnectionSupport::driverName($timed),
                $samples,
            ));
            if ($pipeline) {
                $output->writeln("Pipeline size {$pipelineSize}.");
                $output->writeln('SQL counts come from a separate sequential flush.');
            }
            if (null !== $conflictAt) {
                $output->writeln("Expected conflict at position {$conflictAt}. Throughput omitted for failed flushes.");
            }
            $output->writeln('workload            size    SQL    median ms         ops/s');
            foreach ($selection as $workload) {
                $owned = in_array($workload, OWNER_WORKLOADS, true);
                $fixture = $owned ? 'owned' : 'rows';
                $timedFixtures[$fixture] ??= create_fixture($timed, $owned, $pipeline, $pipelineSize);
                $countedFixtures[$fixture] ??= create_fixture($counted, $owned);
                [$timedRows, $timedUnitOfWork] = $timedFixtures[$fixture];
                [$countedRows, $countedUnitOfWork] = $countedFixtures[$fixture];
                foreach ($sizes as $size) {
                    prepare_fixture($timed, $workload, $size);
                    prepare_fixture($counted, $workload, $size);
                    sample_flush(
                        $counted,
                        $countedRows,
                        $countedUnitOfWork,
                        $workload,
                        $size,
                        $trace,
                        $conflictAt,
                    );
                    $statements = count(array_filter(
                        $trace->entries(),
                        static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
                    ));

                    $durations = [];
                    for ($iteration = -5; $iteration < $samples; ++$iteration) {
                        $elapsed = sample_flush(
                            $timed,
                            $timedRows,
                            $timedUnitOfWork,
                            $workload,
                            $size,
                            conflictAt: $conflictAt,
                        );
                        if ($iteration >= 0) {
                            $durations[] = $elapsed;
                        }
                    }
                    sort($durations, SORT_NUMERIC);
                    $median = ($durations[intdiv($samples - 1, 2)] + $durations[intdiv($samples, 2)]) / 2;
                    $output->writeln(sprintf(
                        '%-18s %5d %6d %12.3f %14s',
                        $workload,
                        $size,
                        $statements,
                        $median,
                        null === $conflictAt ? sprintf('%.0f', (1000 * $size) / $median) : '-',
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
