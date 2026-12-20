<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;
use Ultra\Postgres\Rows;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;

/** @internal */
final readonly class PostgresRowSetStorage implements RowSetStorage
{
    private const int MAX_PARAMETERS = 65_535;
    private const int MAX_CONDITIONAL_BATCH_ROWS = 256;
    private const int MAX_MIXED_INSERT_BATCH_ROWS = 256;
    private const int MAX_RECONCILIATION_OWNERS = 256;
    private const int MAX_MEMBERSHIP_OWNERS = 256;

    /** @param list<string> $keyColumns Validated and ordered by the mapping. */
    public function __construct(
        private PostgresFlush $execution,
        private string $tableName,
        private array $keyColumns,
        private PostgresRowSetSql $sql,
        private MappedRowSetMetadata $mapping,
    ) {}

    public function keyColumns(): array
    {
        return $this->keyColumns;
    }

    public function row(MappedKey $key, array $columns): Future
    {
        $this->assertKey($key);
        $projection = match (true) {
            $columns === $this->sql->columnNames => $this->sql->rowColumns,
            default => implode(', ', array_map($this->quoteColumn(...), array_values(array_unique($columns)))),
        };

        return $this->execution
            ->query(
                sprintf('SELECT %s FROM %s WHERE %s', $projection, $this->sql->table, $this->sql->keyPredicate),
                $this->encodedKeyValues($key),
            )
            ->then(function (Rows $result): array|false {
                $row = $result->fetchAssociative();
                return false === $row ? false : $this->decodeRow($row);
            });
    }

    public function rows(array $columns, ?MappedKey $owner): Future
    {
        $projection = match (true) {
            $columns === $this->keyColumns => $this->sql->keyList,
            $columns === $this->sql->nonKeyColumns => $this->sql->rowSetColumns,
            default => implode(', ', array_map(
                $this->quoteColumn(...),
                array_values(array_unique([...$this->keyColumns, ...$columns])),
            )),
        };

        return $this->execution
            ->query(
                sprintf(
                    'SELECT %s FROM %s%s%s',
                    $projection,
                    $this->sql->table,
                    null === $owner ? '' : $this->sql->ownerWhere,
                    $this->mapping->singleWriter ? '' : ' ORDER BY ' . $this->sql->keyList,
                ),
                $this->ownerParams($owner),
            )
            ->then(function (Rows $result): array {
                $rows = $result->fetchAllAssociative();
                $mapped = [];
                foreach ($rows as $row) {
                    $key = $this->keyFromRow($row);
                    $mapped[] = new MappedRow($key, $this->decodeRow(array_diff_key($row, $key->values)));
                }

                return $mapped;
            });
    }

    /**
     * @param non-empty-array<string,MappedKey> $owners
     * @param list<string> $columns
     * @return Future<array<string,list<MappedRow>>>
     */
    public function rowsForOwners(array $owners, array $columns): Future
    {
        $columns = array_values(array_unique([...$this->keyColumns, ...$columns]));
        $size = max(1, min(self::MAX_MEMBERSHIP_OWNERS, intdiv(self::MAX_PARAMETERS, count($this->sql->ownerColumns))));
        $reads = [];
        foreach (array_chunk($owners, $size, preserve_keys: true) as $group) {
            $params = [];
            foreach ($group as $owner) {
                array_push($params, ...$this->ownerParams($owner));
            }
            $sql = $this->selectTuples(count($group), $columns, $this->sql->ownerColumns, []);
            $ids = array_keys($group);
            $reads[] = $this->execution
                ->query($sql, $params)
                ->then(function (Rows $result) use ($columns, $ids): array {
                    $mapped = [];
                    foreach ($result->fetchAllNumeric() as $values) {
                        $position = (int) array_shift($values);
                        $row = array_combine($columns, $values);
                        $key = $this->keyFromRow($row);
                        $mapped[$ids[$position]][] = new MappedRow(
                            $key,
                            $this->decodeRow(array_diff_key($row, $key->values)),
                        );
                    }
                    return $mapped;
                });
        }
        return 1 === count($reads)
            ? $reads[0]
            : Futures::all($reads)->then(static fn(array $groups): array => array_replace([], ...$groups));
    }

    public function rowsByKeys(array $keys, array $columns): Future
    {
        if (1 === count($keys)) {
            $fingerprint = array_key_first($keys);
            return $this->row($keys[$fingerprint], $columns)->then(
                /** @param array<string,mixed>|false $row */
                static fn(array|false $row): array => false === $row ? [] : [$fingerprint => $row],
            );
        }

        $columns = array_values(array_unique($columns));
        $scope = [] === $this->mapping->scopeColumns ? [] : $this->sharedScope($keys);
        $keyColumns = [] === $scope ? $this->keyColumns : $this->mapping->primaryKey;
        $filters = [];
        $scopeParams = [];
        foreach ($scope as $column => $value) {
            $filters[] = 'mapped_target.' . $this->sql->columns[$column]['assign'];
            $scopeParams[] = $this->encodeColumnValue($column, $value);
        }

        if (1 === count($keyColumns)) {
            return $this->rowsByIds($keys, $columns, $keyColumns[0], $filters, $scopeParams);
        }

        // Composite keys and mixed scopes must keep the values in each tuple paired.
        $params = [];
        foreach ($keys as $key) {
            foreach ($keyColumns as $column) {
                $params[] = $this->encodeColumnValue($column, $key->value($column));
            }
        }
        array_push($params, ...$scopeParams);

        $sql = $this->selectTuples(count($keys), $columns, $keyColumns, $filters);
        $fingerprints = array_keys($keys);
        return $this->execution
            ->query($sql, $params)
            ->then(function (Rows $result) use ($fingerprints, $columns): array {
                $mapped = [];
                foreach ($result->fetchAllNumeric() as $row) {
                    $index = (int) array_shift($row);
                    $mapped[$fingerprints[$index]] = $this->decodeRow(array_combine($columns, $row));
                }

                return $mapped;
            });
    }

    /**
     * @param non-empty-array<string, MappedKey> $keys
     * @param list<string> $columns
     * @param list<string> $filters
     * @param list<mixed> $scopeParams
     * @return Future<array<string, array<string, mixed>>>
     */
    private function rowsByIds(array $keys, array $columns, string $id, array $filters, array $scopeParams): Future
    {
        $ids = [];
        $fingerprints = [];
        foreach ($keys as $fingerprint => $key) {
            $value = $key->value($id);
            $ids[] = $value;
            $fingerprints[$value] = $fingerprint;
        }

        // Key codecs already canonicalized UUIDs and dates to strings.
        $codec = $this->mapping->column($id)->codec;
        $array = new ArrayCodec($codec instanceof IntegerCodec ? $codec : new TextCodec());
        $column = $this->sql->columns[$id];
        $filters[] = 'mapped_target.' . $column['identifier'] . ' = ANY(' . $column['parameter'] . '[])';

        // ANY returns no ordinal. Reuse a projected ID or fetch it just for matching.
        $position = array_search($id, $columns, true);
        $projection = array_map($this->quoteColumn(...), $columns);
        if (false === $position) {
            $projection[] = $column['identifier'];
        }
        $sql = sprintf(
            'SELECT %s FROM %s AS mapped_target WHERE %s',
            implode(', ', $projection),
            $this->sql->table,
            implode(' AND ', $filters),
        );
        return $this->execution
            ->query($sql, [...$scopeParams, $array->encode($ids)])
            ->then(function (Rows $result) use ($fingerprints, $columns, $position): array {
                $mapped = [];
                foreach ($result->fetchAllNumeric() as $row) {
                    $value = false === $position ? array_pop($row) : $row[$position];
                    $mapped[$fingerprints[$value]] = $this->decodeRow(array_combine($columns, $row));
                }

                return $mapped;
            });
    }

    /**
     * Complete named keys may mix scopes. In that case keep every column in the join.
     *
     * @param non-empty-array<string, MappedKey> $keys
     * @return array<string, int|string>
     */
    private function sharedScope(array $keys): array
    {
        $first = $keys[array_key_first($keys)];
        $scope = new MappedKey(array_intersect_key($first->values, $this->mapping->scopeColumnSet));
        foreach ($keys as $key) {
            if (!$key->matches($scope)) {
                return [];
            }
        }

        return $scope->values;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $keyColumns
     * @param list<string> $filters
     */
    private function selectTuples(int $count, array $columns, array $keyColumns, array $filters): string
    {
        $projection = array_map($this->quoteColumn(...), $columns);
        [$aliases, $placeholders, $predicates] = $this->batchKeyColumns($keyColumns);
        $suffix = ', ' . implode(', ', $placeholders) . ')';
        $tuples = [];
        for ($index = 0; $index < $count; ++$index) {
            $tuples[] = '(' . $index . $suffix;
        }

        return sprintf(
            'SELECT incoming.ordinal, mapped_target.%s FROM %s AS mapped_target JOIN (VALUES %s) AS incoming(ordinal, %s) ON %s%s',
            implode(', mapped_target.', $projection),
            $this->sql->table,
            implode(', ', $tuples),
            implode(', ', $aliases),
            implode(' AND ', $predicates),
            [] === $filters ? '' : ' WHERE ' . implode(' AND ', $filters),
        );
    }

    /** @param array<string, mixed> $row */
    private function keyFromRow(array $row): MappedKey
    {
        return $this->mapping->key(array_intersect_key($row, $this->mapping->keyColumnSet));
    }

    public function check(RowSetUpdatePlan $plan): void
    {
        $this->mapping->assertAbsenceChecksSupported($plan);

        $checks = [];
        foreach ($plan->rowUpdates as $update) {
            $this->assertKey($update->key);
            if (!$update->writes()) {
                $checks[] = $update;
            }
        }

        $this->lockAbsentKeys($plan->rowUpdates);
        $this->assertExpectedMemberships($plan->memberships);
        $this->checkRows($checks);
    }

    public function writeRows(array $writes): void
    {
        foreach ($this->writeBatches($writes) as [$batch, $expressions]) {
            if (1 === count($batch)) {
                $this->flushOne($batch[0]);
                continue;
            }

            match ($batch[0]->mode) {
                RowUpdatePlan::MODE_DELETE => $this->flushBatchDelete($batch),
                RowUpdatePlan::MODE_INSERT => $this->flushBatchInsert($batch),
                RowUpdatePlan::MODE_REPLACE => $this->flushBatchReplace($batch),
                RowUpdatePlan::MODE_UPSERT => $this->flushUpsert($batch),
                RowUpdatePlan::MODE_UPDATE => $this->flushBatchUpdate($batch, $expressions),
                default => array_map($this->flushOne(...), $batch),
            };
        }
    }

    public function deleteExcludedRows(RowSetUpdatePlan $plan): void
    {
        $branches = [];
        $params = [];
        foreach ($plan->memberships as $membership) {
            if (null === $membership->retainedRowKeys) {
                continue;
            }
            [$predicate, $values] = $this->excludedRowPredicate($membership->retainedRowKeys, $membership->owner);
            if (
                count($branches) === self::MAX_RECONCILIATION_OWNERS
                || (count($params) + count($values)) > self::MAX_PARAMETERS
            ) {
                $this->deleteExcludedBatch($branches, $params);
                $branches = [];
                $params = [];
            }
            $branches[] = $predicate;
            array_push($params, ...$values);
        }
        $this->deleteExcludedBatch($branches, $params);
    }

    /**
     * @param list<MappedKey> $keys
     * @return array{string, list<mixed>}
     */
    private function excludedRowPredicate(array $keys, ?MappedKey $owner): array
    {
        $where = null === $owner ? [] : $this->sql->ownerPredicates;
        $params = $this->ownerParams($owner);
        $retained = [];
        foreach ($keys as $key) {
            $this->assertKey($key);
            $retained[] = '(' . $this->sql->keyPredicate . ')';
            array_push($params, ...$this->encodedKeyValues($key));
        }
        if ([] !== $retained) {
            $where[] = 'NOT (' . implode(' OR ', $retained) . ')';
        }

        return [[] === $where ? 'TRUE' : '(' . implode(' AND ', $where) . ')', $params];
    }

    /**
     * @param list<string> $branches
     * @param list<mixed> $params
     */
    private function deleteExcludedBatch(array $branches, array $params): void
    {
        if ([] === $branches) {
            return;
        }

        $this->execution->statement(
            sprintf('DELETE FROM %s WHERE %s', $this->sql->table, implode(' OR ', $branches)),
            $params,
        );
    }

    private function flushOne(RowUpdatePlan $update): void
    {
        match ($update->mode) {
            RowUpdatePlan::MODE_DELETE => $this->flushDelete($update),
            RowUpdatePlan::MODE_INSERT => $this->flushInsert($update),
            RowUpdatePlan::MODE_REPLACE => $this->flushReplace($update),
            RowUpdatePlan::MODE_UPSERT => $this->flushUpsert([$update]),
            RowUpdatePlan::MODE_UPDATE => $this->flushUpdate($update),
            default => throw new \LogicException(sprintf('Unsupported row update mode "%s".', $update->mode)),
        };
    }

    /**
     * @param list<RowUpdatePlan> $updates
     * @return iterable<array{list<RowUpdatePlan>, list<PostgresUpdateExpressions>}>
     */
    private function writeBatches(array $updates): iterable
    {
        if (!$this->mapping->singleWriter) {
            yield from $this->groupConsecutive($updates);

            return;
        }

        $groups = [];
        $compiled = [];
        foreach ($updates as $update) {
            $expressions = null;
            if ($this->hasUpdateExpressions($update)) {
                $expressions = $this->compileUpdateExpressions($update);
                $compiled[$update->key->fingerprint()] = $expressions;
            }
            $groups[$this->batchKey($update, $expressions)][] = $update;
        }
        foreach ($groups as $group) {
            yield from $this->groupConsecutive($group, $compiled);
        }
    }

    /**
     * @param list<RowUpdatePlan> $updates
     * @param array<string, PostgresUpdateExpressions>|null $compiled Expressions for pre-grouped single-writer plans.
     * @return iterable<array{list<RowUpdatePlan>, list<PostgresUpdateExpressions>}>
     */
    private function groupConsecutive(array $updates, ?array $compiled = null): iterable
    {
        $alreadyGrouped = null !== $compiled;
        $keyCount = count($this->keyColumns);
        $currentKey = null;
        $current = [];
        $currentExpressions = [];
        $limit = PHP_INT_MAX;
        $boundParams = 0;
        $firstInsertColumns = null;
        $mixedInsert = false;
        foreach ($updates as $index => $update) {
            $updateBatch = RowUpdatePlan::MODE_UPDATE === $update->mode;
            $hasExpressions = [] !== $update->expressions || [] !== $update->expectedExpressions;
            // An isolated update takes the single-row path and needs no batch expression SQL.
            if (
                $hasExpressions
                && (
                    !$updateBatch
                    || !$alreadyGrouped
                    && [] === $currentExpressions
                    && !$this->hasUpdateExpressions($updates[$index + 1] ?? null)
                )
            ) {
                if ([] !== $current) {
                    yield [$current, $currentExpressions];
                }
                yield [[$update], []];
                $current = [];
                $currentExpressions = [];
                $currentKey = null;
                continue;
            }

            $expressions = match (true) {
                !$hasExpressions => null,
                null !== $compiled => $compiled[$update->key->fingerprint()],
                default => $this->compileUpdateExpressions($update),
            };
            $increments = [] !== $update->increments;
            $delete = RowUpdatePlan::MODE_DELETE === $update->mode;
            $replace = RowUpdatePlan::MODE_REPLACE === $update->mode;
            $conditionalDelete = ($delete || $replace) && [] !== $update->expectedColumns;
            $insertColumns = RowUpdatePlan::MODE_INSERT === $update->mode
                ? [...array_keys($update->setColumns), ...array_keys($update->increments)]
                : null;
            if ($alreadyGrouped && null !== $insertColumns) {
                sort($insertColumns, SORT_STRING);
            }
            $columnsWritten = count($update->setColumns) + count($update->increments);
            $paramsForRow = match (true) {
                null !== $insertColumns, RowUpdatePlan::MODE_UPSERT === $update->mode => $keyCount + $columnsWritten,
                $delete => $keyCount + count($update->expectedColumns),
                $replace => $keyCount + max($columnsWritten, count($update->expectedColumns)),
                default => 0,
            };
            $key = $alreadyGrouped ? '' : $this->batchKey($update, $expressions);
            if (
                $key !== $currentKey
                || count($current) >= $limit
                || $conditionalDelete && count($current) >= self::MAX_CONDITIONAL_BATCH_ROWS
                || ($boundParams + $paramsForRow) > self::MAX_PARAMETERS
                || ($mixedInsert || $firstInsertColumns !== $insertColumns)
                && null !== $insertColumns
                && count($current) >= self::MAX_MIXED_INSERT_BATCH_ROWS
            ) {
                if ([] !== $current) {
                    yield [$current, $currentExpressions];
                }
                $currentKey = $key;
                $current = [];
                $currentExpressions = [];
                $limit = PHP_INT_MAX;
                $boundParams = 0;
                $firstInsertColumns = $insertColumns;
                $mixedInsert = false;
                if (null === $insertColumns && ($increments || $updateBatch)) {
                    $limit = intdiv(
                        self::MAX_PARAMETERS,
                        $keyCount
                        + $columnsWritten
                        + count($update->expectedColumns)
                        + count($expressions->values ?? []),
                    );
                    if (!$increments || null !== $expressions) {
                        $limit = min($limit, self::MAX_CONDITIONAL_BATCH_ROWS);
                    }
                }
            }
            $current[] = $update;
            if (null !== $expressions) {
                $currentExpressions[] = $expressions;
            }
            $boundParams += $paramsForRow;
            $mixedInsert = $mixedInsert || $firstInsertColumns !== $insertColumns;
            if ($conditionalDelete) {
                $limit = self::MAX_CONDITIONAL_BATCH_ROWS;
            }
        }
        if ([] !== $current) {
            yield [$current, $currentExpressions];
        }
    }

    private function hasUpdateExpressions(?RowUpdatePlan $update): bool
    {
        return (
            null !== $update
            && RowUpdatePlan::MODE_UPDATE === $update->mode
            && ([] !== $update->expressions || [] !== $update->expectedExpressions)
        );
    }

    private function batchKey(RowUpdatePlan $update, ?PostgresUpdateExpressions $expressions): string
    {
        if (RowUpdatePlan::MODE_INSERT === $update->mode || RowUpdatePlan::MODE_DELETE === $update->mode) {
            return serialize([$update->mode, $update->allowMissing]);
        }
        if (
            !$this->mapping->singleWriter
            && RowUpdatePlan::MODE_REPLACE === $update->mode
            && [] !== $update->expectedColumns
        ) {
            return serialize([$update->mode, $update->key->fingerprint()]);
        }

        $assigned = array_keys($update->setColumns);
        $incremented = array_keys($update->increments);
        // The delete half of a replacement uses its own predicates for each row.
        $expected = RowUpdatePlan::MODE_UPDATE === $update->mode ? array_keys($update->expectedColumns) : [];
        if ($this->mapping->singleWriter) {
            sort($assigned, SORT_STRING);
            sort($incremented, SORT_STRING);
            sort($expected, SORT_STRING);
        }

        $key = [$update->mode, $update->allowMissing, $assigned, $incremented, $expected];
        if (null !== $expressions) {
            $key[] = [$expressions->assignments, $expressions->predicates, $expressions->placeholders];
        }

        return serialize($key);
    }

    private function compileUpdateExpressions(RowUpdatePlan $update): PostgresUpdateExpressions
    {
        $placeholders = [];
        $values = [];
        $bind = static function (string $placeholder, mixed $value) use (&$placeholders, &$values): string {
            $alias = 'expression_' . count($values);
            $placeholders[$alias] = $placeholder;
            $values[] = $value;

            return 'incoming.' . $alias;
        };
        $quote = fn(string $column): string => 'mapped_target.' . $this->quoteColumn($column);
        $bindColumn = fn(string $column, mixed $value): string => $bind(
            $this->sql->columns[$column]['parameter'],
            $this->encodeColumnValue($column, $value),
        );
        $render = static fn(ColumnExpression $expression): string => $expression->sql($quote, $bindColumn, $bind);
        $assignments = $update->expressions;
        if ($this->mapping->singleWriter) {
            ksort($assignments, SORT_STRING);
        }

        $assignmentSql = array_map($render, $assignments);
        $predicateSql = array_map($render, $update->expectedExpressions);

        return new PostgresUpdateExpressions($assignmentSql, $predicateSql, $placeholders, $values);
    }

    /** @param list<RowUpdatePlan> $updates */
    private function flushBatchDelete(array $updates): void
    {
        $branches = [];
        $params = [];
        foreach ($updates as $update) {
            [$where, $values] = $this->conditionalWhere($update);
            $branches[] = '(' . implode(' AND ', $where) . ')';
            array_push($params, ...$values);
        }
        $count = count($updates);
        $this->execution->statement(
            sprintf('DELETE FROM %s WHERE %s', $this->sql->table, implode(' OR ', $branches)),
            $params,
            $updates[0]->allowMissing ? null : $count,
            fn(int $affected): string => sprintf(
                'Batch delete failed for table "%s": expected %d deletions, got %d.',
                $this->tableName,
                $count,
                $affected,
            ),
        );
    }

    /** @param list<RowUpdatePlan> $updates */
    private function flushBatchInsert(array $updates): void
    {
        $first = $updates[0];
        $columnSet = array_fill_keys([
            ...$this->keyColumns,
            ...array_keys($first->setColumns),
            ...array_keys($first->increments),
        ], true);
        if (RowUpdatePlan::MODE_INSERT === $first->mode) {
            foreach ($updates as $update) {
                $columnSet += array_fill_keys([
                    ...array_keys($update->setColumns),
                    ...array_keys($update->increments),
                ], true);
            }
        }
        $columns = array_keys($columnSet);
        $fullRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $tuples = [];
        $params = [];
        foreach ($updates as $update) {
            [$rowColumns, $rowParams] = $this->insertValues($update);
            if ($rowColumns === $columns) {
                $tuples[] = $fullRow;
                array_push($params, ...$rowParams);

                continue;
            }

            $values = array_combine($rowColumns, $rowParams);
            $placeholders = [];
            foreach ($columns as $column) {
                if (array_key_exists($column, $values)) {
                    $placeholders[] = '?';
                    $params[] = $values[$column];
                } else {
                    $placeholders[] = 'DEFAULT';
                }
            }
            $tuples[] = '(' . implode(', ', $placeholders) . ')';
        }
        $count = count($updates);
        $this->execution->statement(
            sprintf(
                'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) DO NOTHING',
                $this->sql->table,
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', $tuples),
                $this->sql->conflictKey,
            ),
            $params,
            $count,
            fn(int $affected): string => sprintf(
                'Batch insert failed for table "%s": %d rows already existed.',
                $this->tableName,
                $count - $affected,
            ),
        );
    }

    /** @param list<RowUpdatePlan> $updates */
    private function flushBatchReplace(array $updates): void
    {
        $this->flushBatchDelete($updates);
        $this->flushBatchInsert($updates);
    }

    /** @param list<RowUpdatePlan> $updates */
    private function flushUpsert(array $updates): void
    {
        $first = $updates[0];
        [$columns, $params] = $this->insertValues($first);
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_slice($updates, 1) as $update) {
            [$rowColumns, $rowParams] = $this->insertValues($update);
            if ($rowColumns !== $columns) {
                $values = array_combine($rowColumns, $rowParams);
                $rowParams = array_map(static fn(string $column): mixed => $values[$column], $columns);
            }
            array_push($params, ...$rowParams);
        }
        $assignments = array_map($this->conflictAssignment(...), array_keys($first->setColumns));
        foreach ($first->increments as $column => $_) {
            $name = $this->quoteColumn($column);
            $assignments[] = $name . ' = mapped_target.' . $name . ' + EXCLUDED.' . $name;
        }
        $action = [] === $assignments ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $assignments);
        $scoped = '' !== $this->sql->scopePredicate;
        if ($scoped) {
            // Even a key-only upsert must distinguish a matching row from an occupied ID.
            if ([] === $assignments) {
                $action = 'DO UPDATE SET ' . $this->conflictAssignment($this->mapping->primaryKey[0]);
            }
            $action .= ' WHERE ' . $this->sql->scopePredicate;
        }
        $this->execution->statement(
            sprintf(
                'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) %s',
                $this->sql->table . ([] === $first->increments && !$scoped ? '' : ' AS mapped_target'),
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', array_fill(0, count($updates), $rowPlaceholder)),
                $this->sql->conflictKey,
                $action,
            ),
            $params,
            $scoped ? count($updates) : null,
            fn(int $affected): string => sprintf('Scoped upsert failed for table "%s".', $this->tableName),
        );
    }

    /**
     * @param list<string> $keyColumns
     * @return array{list<string>, list<string>, list<string>} Incoming names, typed placeholders and join predicates.
     */
    private function batchKeyColumns(array $keyColumns): array
    {
        $aliases = [];
        $placeholders = [];
        $where = [];
        foreach ($keyColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'key_' . $index;
            $placeholders[] = $this->sql->columns[$column]['parameter'];
            $where[] = 'mapped_target.' . $name . ' = incoming.key_' . $index;
        }
        return [$aliases, $placeholders, $where];
    }

    /**
     * @param list<RowUpdatePlan> $updates
     * @param list<PostgresUpdateExpressions> $expressions
     */
    private function flushBatchUpdate(array $updates, array $expressions): void
    {
        $first = $updates[0];
        $setColumns = array_keys($first->setColumns);
        $increments = array_keys($first->increments);
        $expectedColumns = array_keys($first->expectedColumns);
        [$aliases, $placeholders, $where] = $this->batchKeyColumns($this->keyColumns);
        $set = [];
        foreach ($setColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'value_' . $index;
            $placeholders[] = $this->sql->columns[$column]['parameter'];
            $set[] = $name . ' = incoming.value_' . $index;
        }
        foreach ($increments as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'delta_' . $index;
            $placeholders[] = '?::bigint';
            $set[] = $name . ' = mapped_target.' . $name . ' + incoming.delta_' . $index;
        }
        foreach ($expectedColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'expected_' . $index;
            $placeholders[] = $this->sql->columns[$column]['parameter'];
            $where[] = 'mapped_target.' . $name . ' IS NOT DISTINCT FROM incoming.expected_' . $index;
        }
        if ([] !== $expressions) {
            foreach ($expressions[0]->assignments as $column => $expression) {
                $set[] = $this->quoteColumn($column) . ' = ' . $expression;
            }
            array_push($where, ...$expressions[0]->predicates);
            foreach ($expressions[0]->placeholders as $alias => $placeholder) {
                $aliases[] = $alias;
                $placeholders[] = $placeholder;
            }
        }

        $tuple = '(' . implode(', ', $placeholders) . ')';
        $tuples = array_fill(0, count($updates), $tuple);
        $params = [];
        foreach ($updates as $index => $update) {
            array_push($params, ...$this->encodedKeyValues($update->key));
            foreach ($setColumns as $column) {
                $params[] = $this->encodeColumnValue($column, $update->setColumns[$column]);
            }
            foreach ($increments as $column) {
                $params[] = $update->increments[$column];
            }
            foreach ($expectedColumns as $column) {
                $params[] = $this->encodeColumnValue($column, $update->expectedColumns[$column]);
            }
            if ([] !== $expressions) {
                array_push($params, ...$expressions[$index]->values);
            }
        }
        $count = count($updates);
        $this->execution->statement(
            sprintf(
                'UPDATE %s AS mapped_target SET %s FROM (VALUES %s) AS incoming (%s) WHERE %s',
                $this->sql->table,
                implode(', ', $set),
                implode(', ', $tuples),
                implode(', ', $aliases),
                implode(' AND ', $where),
            ),
            $params,
            $first->allowMissing ? null : $count,
            fn(int $affected): string => sprintf(
                'Batch conditional update failed for table "%s": expected %d updates, got %d.',
                $this->tableName,
                $count,
                $affected,
            ),
        );
    }

    /**
     * Share the key lock between absence checks. Writes that can create an absent row take it exclusively.
     * Acquire locks in hash order and use the strongest mode when several keys share a hash.
     *
     * @param list<RowUpdatePlan> $updates
     */
    private function lockAbsentKeys(array $updates): void
    {
        if ($this->mapping->singleWriter || !$this->mapping->protectAbsentKeys) {
            return;
        }

        $locks = [];
        foreach ($updates as $update) {
            $forWrite =
                RowUpdatePlan::MODE_INSERT === $update->mode
                || RowUpdatePlan::MODE_UPSERT === $update->mode
                || RowUpdatePlan::MODE_REPLACE === $update->mode && $update->allowMissing;
            if (!$forWrite && ($update->writes() || RowUpdatePlan::EXPECTED_ABSENT !== $update->expectedPresence)) {
                continue;
            }

            $locks[] = ['key' => $update->key->lockIdentifier(), 'for_write' => $forWrite];
        }

        if ([] === $locks) {
            return;
        }
        $this->execution->lock(
            <<<'SQL'
                SELECT count(CASE WHEN for_write
                    THEN pg_advisory_xact_lock(hashtext(?), key_hash)
                    ELSE pg_advisory_xact_lock_shared(hashtext(?), key_hash)
                END)
                FROM (
                    SELECT hashtext(key) AS key_hash, bool_or(for_write) AS for_write
                    FROM jsonb_to_recordset(?::jsonb) AS requests(key text, for_write boolean)
                    GROUP BY key_hash
                    ORDER BY key_hash
                ) AS locks
                SQL,
            [
                $this->sql->absentRowLockNamespace,
                $this->sql->absentRowLockNamespace,
                json_encode($locks, JSON_THROW_ON_ERROR),
            ],
        );
    }

    /**
     * Checks present and absent rows without writes. Multi-writer row sets also hold the row or advisory locks
     * until the transaction ends.
     *
     * @param list<RowUpdatePlan> $checks
     */
    private function checkRows(array $checks): void
    {
        $present = array_values(array_filter(
            $checks,
            static fn(RowUpdatePlan $check): bool => RowUpdatePlan::EXPECTED_ABSENT !== $check->expectedPresence,
        ));
        if ([] !== $present) {
            $branches = [];
            $params = [];
            foreach ($present as $check) {
                [$where, $whereParams] = $this->conditionalWhere($check);
                $branches[] = '(' . implode(' AND ', $where) . ')';
                array_push($params, ...$whereParams);
            }
            $expected = count($present);
            $this->execution
                ->query(
                    sprintf(
                        'SELECT 1 FROM %s WHERE %s%s',
                        $this->sql->table,
                        implode(' OR ', $branches),
                        $this->mapping->singleWriter ? '' : ' FOR SHARE',
                    ),
                    $params,
                )
                ->then(function (Rows $result) use ($expected): void {
                    $matched = count($result->fetchAllNumeric());
                    if ($matched !== $expected) {
                        $this->execution->conflict(sprintf(
                            'Row expectation failed for table "%s": %d of %d expected rows changed.',
                            $this->tableName,
                            $expected - $matched,
                            $expected,
                        ));
                    }
                });
        }

        $absent = array_values(array_filter(
            $checks,
            static fn(RowUpdatePlan $check): bool => RowUpdatePlan::EXPECTED_ABSENT === $check->expectedPresence,
        ));
        if ([] !== $absent) {
            $params = [];
            foreach ($absent as $check) {
                array_push($params, ...$this->encodedKeyValues($check->key));
            }
            $this->execution
                ->query(
                    sprintf(
                        'SELECT count(*) FROM %s WHERE %s',
                        $this->sql->table,
                        implode(' OR ', array_fill(0, count($absent), '(' . $this->sql->keyPredicate . ')')),
                    ),
                    $params,
                )
                ->then(function (Rows $result): void {
                    $existing = (int) $result->fetchOne();
                    if (0 !== $existing) {
                        $this->execution->conflict(sprintf(
                            'Row expectation failed for table "%s": %d expected absent rows exist.',
                            $this->tableName,
                            $existing,
                        ));
                    }
                });
        }
    }

    /** @param list<RowMembershipPlan> $memberships */
    private function assertExpectedMemberships(array $memberships): void
    {
        $expected = array_values(array_filter(
            $memberships,
            static fn(RowMembershipPlan $membership): bool => null !== $membership->expectedRowKeys,
        ));
        if (count($expected) <= 1 || [] === $this->sql->ownerColumns) {
            foreach ($expected as $membership) {
                $this->assertExpectedRowKeys($membership);
            }

            return;
        }

        $batchSize = max(1, min(self::MAX_MEMBERSHIP_OWNERS, intdiv(
            self::MAX_PARAMETERS,
            count($this->sql->ownerColumns),
        )));
        foreach (array_chunk($expected, $batchSize) as $batch) {
            if (1 === count($batch)) {
                $this->assertExpectedRowKeys($batch[0]);
                continue;
            }

            $this->assertExpectedOwnerRows($batch);
        }
    }

    private function assertExpectedRowKeys(RowMembershipPlan $membership): void
    {
        if (!$this->mapping->singleWriter) {
            $this->execution->lock('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [
                $this->tableName,
                $this->membershipLockKey($membership),
            ]);
        }

        $this->rows($this->keyColumns(), $membership->owner)->then(function (array $rows) use ($membership): void {
            $this->assertMatchingMembership($membership, $rows);
        });
    }

    /** @param list<RowMembershipPlan> $batch */
    private function assertExpectedOwnerRows(array $batch): void
    {
        if (!$this->mapping->singleWriter) {
            $this->lockExpectedOwners($batch);
        }

        $aliases = ['position'];
        $types = ['-1'];
        $predicates = [];
        foreach ($this->sql->ownerColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $alias = 'owner_' . $index;
            $aliases[] = $alias;
            $types[] = '(NULL::' . $this->sql->table . ').' . $name;
            $predicates[] = 'mapped_target.' . $name . ' = requested.' . $alias;
        }

        // The first tuple supplies physical types and collations. Its NULL owner cannot match any row.
        $tuples = ['(' . implode(', ', $types) . ')'];
        $placeholders = implode(', ', array_fill(0, count($predicates), '?'));
        $params = [];
        foreach ($batch as $position => $membership) {
            $tuples[] = sprintf('(%d, %s)', $position, $placeholders);
            array_push($params, ...$this->ownerParams($membership->owner));
        }
        $projection = implode(', ', array_map(
            fn(string $column): string => 'mapped_target.' . $this->quoteColumn($column),
            $this->keyColumns,
        ));
        $this->execution
            ->query(
                sprintf(
                    'SELECT requested.position, %s FROM (VALUES %s) AS requested (%s) JOIN %s AS mapped_target ON %s',
                    $projection,
                    implode(', ', $tuples),
                    implode(', ', $aliases),
                    $this->sql->table,
                    implode(' AND ', $predicates),
                ),
                $params,
            )
            ->then(function (Rows $result) use ($batch): void {
                $stored = $result->fetchAllNumeric();

                $rowsByPosition = [];
                foreach ($stored as $row) {
                    $position = (int) array_shift($row);
                    $key = $this->mapping->key(array_combine($this->keyColumns, $row));
                    $rowsByPosition[$position][] = new MappedRow($key, []);
                }
                foreach ($batch as $position => $membership) {
                    $this->assertMatchingMembership($membership, $rowsByPosition[$position] ?? []);
                }
            });
    }

    /** @param list<RowMembershipPlan> $batch */
    private function lockExpectedOwners(array $batch): void
    {
        // Lock in plan order. A separate read takes its snapshot after any lock wait under READ COMMITTED.
        $this->execution->lock(
            <<<'SQL'
                SELECT count(pg_advisory_xact_lock(hashtext(?), hashtext(lock_key)))
                FROM (
                    SELECT lock_key
                    FROM jsonb_array_elements_text(?::jsonb) WITH ORDINALITY AS requests(lock_key, position)
                    ORDER BY position
                ) AS ordered_requests
                SQL,
            [$this->tableName, json_encode(array_map($this->membershipLockKey(...), $batch), JSON_THROW_ON_ERROR)],
        );
    }

    private function membershipLockKey(RowMembershipPlan $membership): string
    {
        return json_encode([$this->keyColumns, $membership->owner?->values], JSON_THROW_ON_ERROR);
    }

    /** @param list<MappedRow> $rows */
    private function assertMatchingMembership(RowMembershipPlan $membership, array $rows): void
    {
        if (!$membership->matchesExpectedRows($rows)) {
            $this->execution->conflict(sprintf(
                'Row-set expectation failed for table "%s": row keys changed.',
                $this->tableName,
            ));
        }
    }

    private function flushDelete(RowUpdatePlan $update): void
    {
        [$where, $params] = $this->conditionalWhere($update);
        $this->execution->statement(
            sprintf('DELETE FROM %s WHERE %s', $this->sql->table, implode(' AND ', $where)),
            $params,
            $update->allowMissing ? null : 1,
            fn(int $affected): string => $this->conflictMessage('Conditional delete failed', $update),
        );
    }

    private function flushInsert(RowUpdatePlan $update): void
    {
        [$columns, $params] = $this->insertValues($update);
        $this->execution->statement(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO NOTHING',
                $this->sql->table,
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', array_fill(0, count($columns), '?')),
                $this->sql->conflictKey,
            ),
            $params,
            1,
            fn(int $affected): string => $this->conflictMessage(
                'Insert failed because the row already exists',
                $update,
            ),
        );
    }

    private function flushReplace(RowUpdatePlan $update): void
    {
        $this->flushDelete($update);
        $this->flushInsert($update);
    }

    private function flushUpdate(RowUpdatePlan $update): void
    {
        $set = [];
        $params = [];
        foreach ($update->setColumns as $column => $value) {
            $set[] = $this->assignment($column);
            $params[] = $this->encodeColumnValue($column, $value);
        }
        foreach ($update->increments as $column => $delta) {
            $name = $this->quoteColumn($column);
            $set[] = $name . ' = ' . $name . ' + ?::bigint';
            $params[] = $delta;
        }
        foreach ($update->expressions as $column => $expression) {
            $set[] = $this->quoteColumn($column) . ' = ' . $this->expressionSql($expression, $params);
        }
        [$where, $whereParams] = $this->conditionalWhere($update);
        array_push($params, ...$whereParams);

        $this->execution->statement(
            sprintf('UPDATE %s SET %s WHERE %s', $this->sql->table, implode(', ', $set), implode(' AND ', $where)),
            $params,
            $update->allowMissing ? null : 1,
            fn(int $affected): string => $this->conflictMessage('Conditional update failed', $update),
        );
    }

    /** @return array{list<string>, list<mixed>} */
    private function conditionalWhere(RowUpdatePlan $update): array
    {
        $where = $this->sql->keyPredicates;
        $params = $this->encodedKeyValues($update->key);
        foreach ($update->expectedColumns as $column => $value) {
            $where[] = $this->sql->columns[$column]['compare'];
            $params[] = $this->encodeColumnValue($column, $value);
        }
        foreach ($update->expectedExpressions as $expression) {
            $where[] = $this->expressionSql($expression, $params);
        }

        return [$where, $params];
    }

    /** @param list<mixed> $params */
    private function expressionSql(ColumnExpression $expression, array &$params): string
    {
        return $expression->sql(
            $this->quoteColumn(...),
            function (string $column, mixed $value) use (&$params): string {
                $params[] = $this->encodeColumnValue($column, $value);

                return $this->sql->columns[$column]['parameter'];
            },
            static function (string $placeholder, int|string $value) use (&$params): string {
                $params[] = $value;

                return $placeholder;
            },
        );
    }

    /** @return array{list<string>, list<mixed>} */
    private function insertValues(RowUpdatePlan $update): array
    {
        $columns = $this->keyColumns();
        $params = $this->encodedKeyValues($update->key);
        foreach ([...$update->setColumns, ...$update->increments] as $column => $value) {
            $columns[] = $column;
            $params[] = $this->encodeColumnValue($column, $value);
        }

        return [$columns, $params];
    }

    /** @return list<mixed> */
    private function encodedKeyValues(MappedKey $key): array
    {
        return array_map(fn(string $column): mixed => $this->encodeColumnValue(
            $column,
            $key->value($column),
        ), $this->keyColumns());
    }

    /** @return list<mixed> */
    private function ownerParams(?MappedKey $owner): array
    {
        if (null === $owner) {
            return [];
        }

        return array_map(fn(string $column): mixed => $this->encodeColumnValue(
            $column,
            $owner->value($column),
        ), $this->sql->ownerColumns);
    }

    private function quoteColumn(string $column): string
    {
        return $this->sql->columns[$column]['identifier'];
    }

    private function assignment(string $column): string
    {
        return $this->sql->columns[$column]['assign'];
    }

    private function conflictAssignment(string $column): string
    {
        return $this->sql->columns[$column]['excluded'];
    }

    private function encodeColumnValue(string $column, mixed $value): mixed
    {
        $encoded = $this->mapping->column($column)->encode($value);

        // PDO can bind false as an empty string.
        return match ($encoded) {
            true => 'true',
            false => 'false',
            default => $encoded,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeRow(array $row): array
    {
        foreach ($row as $column => $value) {
            $row[$column] = isset($this->mapping->keyColumnSet[$column])
                ? $this->mapping->keyValue($column, $value)
                : $this->mapping->column($column)->decode($value);
        }

        return $row;
    }

    private function assertKey(MappedKey $key): void
    {
        $key->assertColumns($this->keyColumns());
    }

    private function conflictMessage(string $message, RowUpdatePlan $update): string
    {
        return sprintf('%s for table "%s" and key %s.', $message, $this->tableName, $update->key);
    }
}
