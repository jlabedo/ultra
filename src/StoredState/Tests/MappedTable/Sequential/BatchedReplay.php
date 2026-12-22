<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Sequential;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/**
 * Submit one complete scenario through the public row set with exactly one flush.
 *
 * @phpstan-import-type Row from SequentialPostgres
 * @phpstan-import-type Step from SequentialPostgres
 * @phpstan-import-type Result from SequentialPostgres
 */
final readonly class BatchedReplay
{
    private const array KEY = ['owner', 'id'];
    private const array COLUMNS = ['status', 'note', 'units', 'payload'];

    public function __construct(
        private Connection|InMemoryRowDatabase $storage,
        private bool $singleWriter = false,
    ) {
        if ($storage instanceof Connection) {
            $storage->executeStatement('CREATE TEMP TABLE batched_rows (LIKE pg_temp.sequential_rows INCLUDING ALL)');
        }
    }

    /**
     * @param list<Row> $initial
     * @param list<Step> $steps
     * @return Result
     */
    public function run(array $initial, array $steps, bool $mergeWrites = true): array
    {
        $owned = array_any($steps, static fn(array $s): bool => 'reconcile' === $s[0] && null !== $s[1]);
        $table = new TableDefinition(
            'batched_rows',
            columns: [
                new ColumnDefinition('owner', type: 'text'),
                new ColumnDefinition('id', type: 'text'),
                new ColumnDefinition('status', type: 'text', nullable: true),
                new ColumnDefinition('note', type: 'text', nullable: true),
                new ColumnDefinition('units', type: 'integer', defaultExpression: '0'),
                new ColumnDefinition('payload', type: 'jsonb', nullable: true),
            ],
            primaryKey: self::KEY,
            attributes: [new BatchedRowMapping(
                ownerColumns: $owned ? ['owner'] : [],
                singleWriter: $this->singleWriter,
                mergeWrites: $mergeWrites,
            )],
        );

        $adapter = $this->storage instanceof Connection
            ? new PostgresMappedTableAdapter($this->storage)
            : new InMemoryMappedTableAdapter($this->storage);
        $rows = $adapter->compileRowSet($table)();
        $unit = new MappedTableUnitOfWork(['batched_rows' => $rows], $adapter);
        $this->storage->beginTransaction();
        try {
            foreach ($initial as $row) {
                if ($this->storage instanceof Connection) {
                    if (isset($row['payload'])) {
                        $row['payload'] = json_encode(
                            $row['payload'],
                            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
                        );
                    }
                    $this->storage->insert('batched_rows', $row);
                } else {
                    $seed = self::mappedRow($row);
                    $this->storage->writeRowByKey('batched_rows', $seed->key, $seed->columns + ['units' => 0]);
                }
            }

            $error = null;
            $this->storage->beginTransaction();
            try {
                foreach ($steps as $step) {
                    self::submit($rows, $step);
                }
                $unit->flush();
                $this->storage->commit();
            } catch (\Throwable $e) {
                $this->storage->rollBack();
                $error = self::failure($e);
            }

            // Inspect the persisted values directly, including omitted defaults in memory.
            $stored = $this->storage instanceof Connection
                ? $adapter->rows('batched_rows', self::COLUMNS, null)
                : $this->storage->rowsByKey('batched_rows', self::KEY, self::COLUMNS);
            $result = array_map(static fn(MappedRow $r): array => $r->key->values + $r->columns, $stored);
            usort(
                $result,
                static fn(array $a, array $b): int => strcmp($a['owner'], $b['owner']) ?: strcmp($a['id'], $b['id']),
            );
            return ['error' => $error, 'rows' => $result];
        } finally {
            $this->storage->rollBack();
        }
    }

    /** Normalize known Ultra failures without consulting the reference outcome. */
    private static function failure(\Throwable $e): string
    {
        if ($e instanceof DriverException) {
            return $e->getSQLState() ?? throw $e;
        }
        if ($e instanceof ConcurrencyException && str_contains(strtolower($e->getMessage()), 'insert failed')) {
            return '23505';
        }
        if (
            $e instanceof \InvalidArgumentException
            && str_ends_with($e->getMessage(), 'This column is not nullable.')
        ) {
            return '23502';
        }
        if (
            $e instanceof \OverflowException
            || $e instanceof \InvalidArgumentException
            && 'Mapped integer is outside the PostgreSQL integer range.' === $e->getMessage()
        ) {
            return '22003';
        }
        if (
            $e instanceof \InvalidArgumentException
            && 'An increment requires an integer base value.' === $e->getMessage()
        ) {
            return '22P02';
        }
        if (!$e instanceof ConcurrencyException && !$e instanceof \InvalidArgumentException) {
            throw $e;
        }
        return $e::class . ' ' . $e->getMessage();
    }

    /** @param Row $row */
    private static function mappedRow(array $row): MappedRow
    {
        $key = array_intersect_key($row, array_flip(self::KEY));
        return new MappedRow($key, array_diff_key($row, $key));
    }

    /** @param Step $step */
    private static function submit(BatchedRowSet $rows, array $step): void
    {
        [$op, $target] = $step;
        if ('reconcile' === $op) {
            $desired = array_map(self::mappedRow(...), $step[2]);
            if (null === $target) {
                $rows->reconcileRows($desired);
            } else {
                $rows->reconcileForOwner(['owner' => $target], $desired);
            }
            return;
        }
        $row = $rows->withKey(array_combine(self::KEY, $target));
        $when = null;
        if (isset($step[3]) && is_array($step[3])) {
            if ('increment' !== $op && 1 !== count($step[2])) {
                throw new \LogicException('A conditional assignment targets exactly one column.');
            }
            [$column, $comparison, $value] = $step[3];
            $when = match ($comparison) {
                'equals' => RowCondition::equals($column, $value),
                'atLeast' => RowCondition::atLeast($column, $value),
            };
        }
        match ($op) {
            'insert' => $row->insert($step[2]),
            'insertIfAbsent' => $row->insertIfAbsent($step[2]),
            'upsert' => $row->upsert($step[2]),
            'delete', 'deleteIfPresent' => $row->delete(),
            default => $row->update(match ($op) {
                'update', 'updateIfPresent' => null === $when
                    ? $step[2]
                    : new RowChanges()->set(array_key_first($step[2]), reset($step[2]), $when),
                'increment' => new RowChanges()->increment('units', $step[2], $when),
                'append' => new RowChanges()->appendJsonValue('payload', $step[2]),
                'add' => new RowChanges()->addJsonValueIfAbsent('payload', $step[2]),
                'remove' => new RowChanges()->removeJsonValue('payload', $step[2]),
                'merge' => new RowChanges()->mergeJsonObject('payload', $step[2]),
                'incrementJsonKey' => new RowChanges()->incrementJsonKey('payload', $step[2], $step[3]),
            }),
        };
    }
}
