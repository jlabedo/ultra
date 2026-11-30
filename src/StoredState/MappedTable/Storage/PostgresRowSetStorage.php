<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\Codec\ArrayCodec;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedTablePolicy;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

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
        private Connection $connection,
        private string $tableName,
        private array $keyColumns,
        private PostgresRowSetSql $sql,
        private MappedRowSetMetadata $mapping,
        private MappedTablePolicy $policy = new MappedTablePolicy(),
    ) {}

    public function keyColumns(): array
    {
        return $this->keyColumns;
    }

    public function row(MappedKey $key, array $columns): array|false
    {
        $this->assertKey($key);
        $projection = match (true) {
            $columns === $this->sql->columnNames => $this->sql->rowColumns,
            default => implode(', ', array_map($this->quoteColumn(...), array_values(array_unique($columns)))),
        };

        $row = $this->connection->fetchAssociative(
            sprintf('SELECT %s FROM %s WHERE %s', $projection, $this->sql->table, $this->sql->keyPredicate),
            $this->encodedKeyValues($key),
        );

        return false === $row ? false : $this->decodeRow($row);
    }

    public function rows(array $columns, ?MappedKey $owner): array
    {
        $projection = match (true) {
            $columns === $this->keyColumns => $this->sql->keyList,
            $columns === $this->sql->nonKeyColumns => $this->sql->rowSetColumns,
            default => implode(', ', array_map(
                $this->quoteColumn(...),
                array_values(array_unique([...$this->keyColumns, ...$columns])),
            )),
        };

        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT %s FROM %s%s ORDER BY %s',
                $projection,
                $this->sql->table,
                null === $owner ? '' : $this->sql->ownerWhere,
                $this->sql->keyList,
            ),
            $this->ownerParams($owner),
        );

        $mapped = [];
        foreach ($rows as $row) {
            $row = $this->decodeRow($row);
            $key = $this->keyFromRow($row);
            $mapped[] = new MappedRow($key, array_diff_key($row, $key->values));
        }

        return $mapped;
    }

    public function rowsByKeys(array $keys, array $columns): array
    {
        $columns = array_values(array_unique($columns));
        $projection = implode(', ', array_map($this->quoteColumn(...), $columns));
        // Associate each result with the requested key independently of the result order.
        $querySuffix = sprintf(', %s FROM %s WHERE %s', $projection, $this->sql->table, $this->sql->keyPredicate);
        $fingerprints = array_keys($keys);
        $branches = [];
        $params = [];
        foreach ($fingerprints as $index => $fingerprint) {
            $branches[] = 'SELECT ' . $index . $querySuffix;
            array_push($params, ...$this->encodedKeyValues($keys[$fingerprint]));
        }

        $mapped = [];
        foreach ($this->connection->fetchAllNumeric(implode(' UNION ALL ', $branches), $params) as $row) {
            $index = (int) array_shift($row);
            $mapped[$fingerprints[$index]] = $this->decodeRow(array_combine($columns, $row));
        }

        return $mapped;
    }

    /** @param array<string, mixed> $row */
    private function keyFromRow(array $row): MappedKey
    {
        return $this->mapping->key(array_intersect_key($row, $this->mapping->keyColumnSet));
    }

    public function check(RowSetUpdatePlan $plan): void
    {
        $this->policy->assertSupported($plan, $this->tableName);

        $checks = [];
        foreach ($plan->rowUpdates as $update) {
            $this->assertKey($update->key);
            if (!$update->writes()) {
                $checks[] = $update;
            }
        }

        $this->lockAbsentKeys($plan->rowUpdates);
        $this->assertExpectedMemberships($plan->memberships);
        $this->lockWriteTargets($plan);
        $this->checkRows($checks);
    }

    public function writeRows(array $writes): void
    {
        foreach ($this->groupConsecutive($writes) as $batch) {
            if (1 === count($batch)) {
                $this->flushOne($batch[0]);
                continue;
            }

            match ($batch[0]->mode) {
                RowUpdatePlan::MODE_DELETE => $this->flushBatchDelete($batch),
                RowUpdatePlan::MODE_INSERT => $this->flushBatchInsert($batch),
                RowUpdatePlan::MODE_REPLACE => $this->flushBatchReplace($batch),
                RowUpdatePlan::MODE_UPSERT => $this->flushUpsert($batch),
                RowUpdatePlan::MODE_UPDATE => $this->flushBatchUpdate($batch),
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

        $this->connection->executeStatement(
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
     * @return list<list<RowUpdatePlan>>
     */
    private function groupConsecutive(array $updates): array
    {
        $groups = [];
        $currentKey = null;
        $current = [];
        $limit = PHP_INT_MAX;
        $boundParams = 0;
        $firstInsertColumns = null;
        $mixedInsert = false;
        foreach ($updates as $update) {
            $increments = [] !== $update->increments;
            $updateBatch = RowUpdatePlan::MODE_UPDATE === $update->mode;
            $delete = RowUpdatePlan::MODE_DELETE === $update->mode;
            $conditionalDelete = $delete && [] !== $update->expectedColumns;
            $insertColumns = RowUpdatePlan::MODE_INSERT === $update->mode
                ? [...array_keys($update->setColumns), ...array_keys($update->increments)]
                : null;
            $paramsForRow = match (true) {
                null !== $insertColumns => count($this->keyColumns) + count($insertColumns),
                $delete => count($this->keyColumns) + count($update->expectedColumns),
                default => 0,
            };
            $key = match (true) {
                null !== $insertColumns => 'insert',
                $increments || $updateBatch => serialize([
                    $update->mode,
                    array_keys($update->setColumns),
                    array_keys($update->increments),
                    array_keys($update->expectedColumns),
                    // A conditional replacement must enforce its own optimistic predicates.
                    RowUpdatePlan::MODE_REPLACE === $update->mode && [] !== $update->expectedColumns
                        ? $update->key->fingerprint()
                        : null,
                ]),
                default => match ($update->mode) {
                    RowUpdatePlan::MODE_UPSERT => 'upsert:' . implode(',', array_keys($update->setColumns)),
                    RowUpdatePlan::MODE_DELETE => 'delete',
                    RowUpdatePlan::MODE_REPLACE => [] === $update->expectedColumns
                        ? 'replace:' . implode(',', array_keys($update->setColumns))
                        : 'replace:' . $update->key->fingerprint(),
                    default => $update->mode . ':' . $update->key->fingerprint(),
                },
            };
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
                    $groups[] = $current;
                }
                $currentKey = $key;
                $current = [];
                $limit = PHP_INT_MAX;
                $boundParams = 0;
                $firstInsertColumns = $insertColumns;
                $mixedInsert = false;
                if (null === $insertColumns && ($increments || $updateBatch)) {
                    $limit = intdiv(
                        self::MAX_PARAMETERS,
                        count($this->keyColumns)
                        + count($update->setColumns)
                        + count($update->increments)
                        + count($update->expectedColumns),
                    );
                    if (!$increments) {
                        $limit = min($limit, self::MAX_CONDITIONAL_BATCH_ROWS);
                    }
                }
            }
            $current[] = $update;
            $boundParams += $paramsForRow;
            $mixedInsert = $mixedInsert || $firstInsertColumns !== $insertColumns;
            if ($conditionalDelete) {
                $limit = self::MAX_CONDITIONAL_BATCH_ROWS;
            }
        }
        if ([] !== $current) {
            $groups[] = $current;
        }

        return $groups;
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
        $affected = $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE %s', $this->sql->table, implode(' OR ', $branches)),
            $params,
        );
        if ($affected !== count($updates)) {
            throw new ConcurrencyException(sprintf(
                'Batch delete failed for table "%s": expected %d deletions, got %d.',
                $this->tableName,
                count($updates),
                $affected,
            ));
        }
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
        $affected = $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) DO NOTHING',
                $this->sql->table,
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', $tuples),
                $this->sql->keyList,
            ),
            $params,
        );
        if ($affected !== count($updates)) {
            throw new ConcurrencyException(sprintf(
                'Batch insert failed for table "%s": %d rows already existed.',
                $this->tableName,
                count($updates) - $affected,
            ));
        }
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
            [, $rowParams] = $this->insertValues($update);
            array_push($params, ...$rowParams);
        }
        $assignments = array_map($this->conflictAssignment(...), array_keys($first->setColumns));
        foreach ($first->increments as $column => $_) {
            $name = $this->quoteColumn($column);
            $assignments[] = $name . ' = mapped_target.' . $name . ' + EXCLUDED.' . $name;
        }
        $action = [] === $assignments ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $assignments);
        $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) %s',
                $this->sql->table . ([] === $first->increments ? '' : ' AS mapped_target'),
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', array_fill(0, count($updates), $rowPlaceholder)),
                $this->sql->keyList,
                $action,
            ),
            $params,
        );
    }

    /** @param list<RowUpdatePlan> $updates */
    private function flushBatchUpdate(array $updates): void
    {
        $first = $updates[0];
        $keyColumns = $this->keyColumns();
        $setColumns = array_keys($first->setColumns);
        $increments = array_keys($first->increments);
        $expectedColumns = array_keys($first->expectedColumns);
        $aliases = ['active'];
        $types = ['FALSE'];
        $where = ['incoming.active'];
        $set = [];
        foreach ($keyColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'key_' . $index;
            $types[] = '(NULL::' . $this->sql->table . ').' . $name;
            $where[] = 'mapped_target.' . $name . ' = incoming.key_' . $index;
        }
        foreach ($setColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'value_' . $index;
            $types[] = '(NULL::' . $this->sql->table . ').' . $name;
            $set[] = $name . ' = incoming.value_' . $index;
        }
        foreach ($increments as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'delta_' . $index;
            $types[] = 'NULL::bigint';
            $set[] = $name . ' = mapped_target.' . $name . ' + incoming.delta_' . $index;
        }
        foreach ($expectedColumns as $index => $column) {
            $name = $this->quoteColumn($column);
            $aliases[] = 'expected_' . $index;
            $types[] = '(NULL::' . $this->sql->table . ').' . $name;
            $where[] = 'mapped_target.' . $name . ' IS NOT DISTINCT FROM incoming.expected_' . $index;
        }

        // The inactive tuple supplies the SQL types for the parameters without reading the table.
        $placeholder = '(TRUE, ' . implode(', ', array_fill(0, count($aliases) - 1, '?')) . ')';
        $tuples = ['(' . implode(', ', $types) . ')', ...array_fill(0, count($updates), $placeholder)];
        $params = [];
        foreach ($updates as $update) {
            array_push($params, ...$this->encodedKeyValues($update->key));
            foreach ($update->setColumns as $column => $value) {
                $params[] = $this->encodeColumnValue($column, $value);
            }
            array_push($params, ...array_values($update->increments));
            foreach ($update->expectedColumns as $column => $value) {
                $params[] = $this->encodeColumnValue($column, $value);
            }
        }
        $valuesSql = 'VALUES ' . implode(', ', $tuples);
        $aliasesSql = implode(', ', $aliases);
        $updateSql = sprintf(
            'UPDATE %s AS mapped_target SET %s FROM %s WHERE %s',
            $this->sql->table,
            implode(', ', $set),
            [] === $increments ? 'incoming' : sprintf('(%s) AS incoming (%s)', $valuesSql, $aliasesSql),
            implode(' AND ', $where),
        );
        if ([] !== $increments) {
            $affected = $this->connection->executeStatement($updateSql, $params);
        } else {
            $sql = <<<'SQL'
                WITH incoming (%s) AS (%s),
                duplicate_keys AS (SELECT 1 FROM incoming WHERE active GROUP BY %s HAVING count(*) > 1),
                changed AS (%s AND NOT EXISTS (SELECT 1 FROM duplicate_keys) RETURNING 1)
                SELECT CASE WHEN EXISTS (SELECT 1 FROM duplicate_keys) THEN NULL ELSE (SELECT count(*) FROM changed) END
                SQL;
            $affected = $this->connection->fetchOne(
                sprintf(
                    $sql,
                    $aliasesSql,
                    $valuesSql,
                    implode(', ', array_slice($aliases, 1, count($keyColumns))),
                    $updateSql,
                ),
                $params,
            );
            if (null === $affected) {
                // Native mappings can supply two spellings for one PostgreSQL key. Apply those writes in plan order.
                foreach ($updates as $update) {
                    $this->flushUpdate($update);
                }

                return;
            }
        }
        if ((int) $affected !== count($updates)) {
            throw new ConcurrencyException(sprintf(
                'Batch conditional update failed for table "%s": expected %d updates, got %d.',
                $this->tableName,
                count($updates),
                (int) $affected,
            ));
        }
    }

    /**
     * Share the key lock between absence checks. Inserts and upserts take an exclusive lock on the same key.
     * Acquire locks in hash order and use the strongest mode when several keys share a hash.
     *
     * @param list<RowUpdatePlan> $updates
     */
    private function lockAbsentKeys(array $updates): void
    {
        if (!$this->policy->allowAbsentObservations) {
            return;
        }

        $locks = [];
        foreach ($updates as $update) {
            $forWrite = RowUpdatePlan::MODE_INSERT === $update->mode || RowUpdatePlan::MODE_UPSERT === $update->mode;
            if (!$forWrite && ($update->writes() || RowUpdatePlan::EXPECTED_ABSENT !== $update->expectedPresence)) {
                continue;
            }

            $locks[] = ['key' => $update->key->lockIdentifier(), 'for_write' => $forWrite];
        }

        if ([] === $locks) {
            return;
        }
        $this->connection->executeQuery(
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

    private function lockWriteTargets(RowSetUpdatePlan $plan): void
    {
        $required = [];
        $optional = [];
        $presentChecks = [];
        foreach ($plan->rowUpdates as $row) {
            if (RowUpdatePlan::MODE_UPSERT === $row->mode) {
                $optional[] = $row->key;
            } elseif ($row->writes() && RowUpdatePlan::MODE_INSERT !== $row->mode) {
                $required[] = $row->key;
            } elseif (!$row->writes() && RowUpdatePlan::EXPECTED_ABSENT !== $row->expectedPresence) {
                $presentChecks[] = $row->key;
            }
        }

        $owners = [];
        $wholeTable = false;
        foreach ($plan->memberships as $membership) {
            if (null === $membership->retainedRowKeys) {
                continue;
            }
            if (null === $membership->owner) {
                $wholeTable = true;
            } else {
                $owners[] = $membership->owner;
            }
        }
        if ([] === $required && [] === $optional && [] === $owners && !$wholeTable) {
            return;
        }

        // Use the strongest row lock in a mixed read/write plan so check-only rows do not introduce an upgrade.
        array_push($required, ...$presentChecks);
        $this->lockRowsInKeyOrder($required, $optional, $owners, $wholeTable);
    }

    /**
     * @param list<MappedKey> $required
     * @param list<MappedKey> $optional
     * @param list<MappedKey> $owners
     */
    private function lockRowsInKeyOrder(array $required, array $optional, array $owners, bool $wholeTable): void
    {
        $keys = [...$required, ...$optional];
        $parameterCount =
            (count($keys) * count($this->keyColumns)) + (count($owners) * count($this->sql->ownerColumns));
        $columnTypes = $parameterCount > self::MAX_PARAMETERS ? $this->lockColumnTypes() : [];
        [$requested, $join, $params] = $this->lockKeySource('requested', $this->keyColumns, $keys, $columnTypes);

        $where = 'requested.position IS NOT NULL';
        if ($wholeTable) {
            $where = 'TRUE';
        } elseif ([] !== $owners) {
            [$scopes, $match, $ownerParams] = $this->lockKeySource(
                'scopes',
                $this->sql->ownerColumns,
                $owners,
                $columnTypes,
            );
            $where .= sprintf(' OR EXISTS (SELECT 1 FROM %s WHERE %s)', $scopes, $match);
            array_push($params, ...$ownerParams);
        }

        $order = array_map(
            fn(string $column): string => 'mapped_target.' . $this->quoteColumn($column),
            $this->keyColumns,
        );
        // LEFT JOIN keeps scoped rows without an explicit plan. Each required request occupies its own position.
        $matched = (int) $this->connection->fetchOne(
            sprintf(
                'SELECT count(*) FILTER (WHERE position <= %d) FROM ('
                . 'SELECT requested.position FROM %s AS mapped_target LEFT JOIN %s ON %s '
                . 'WHERE %s ORDER BY %s FOR UPDATE OF mapped_target) AS locked_rows',
                count($required),
                $this->sql->table,
                $requested,
                $join,
                $where,
                implode(', ', $order),
            ),
            $params,
        );
        if ($matched !== count($required)) {
            throw new ConcurrencyException(sprintf(
                'Row lock expectation failed for table "%s": expected %d required rows, locked %d.',
                $this->tableName,
                count($required),
                $matched,
            ));
        }
    }

    /**
     * @param list<string> $columns
     * @param list<MappedKey> $keys
     * @param array<string, string> $columnTypes Physical PostgreSQL types for the packed array path.
     * @return array{string, string, list<mixed>} Source relation, key equality predicate and parameters.
     */
    private function lockKeySource(string $alias, array $columns, array $keys, array $columnTypes): array
    {
        $types = [];
        $fields = [];
        $matches = [];
        foreach ($columns as $index => $column) {
            $name = $this->quoteColumn($column);
            $field = 'key_' . $index;
            $types[] = '(NULL::' . $this->sql->table . ').' . $name;
            $fields[] = $field;
            $matches[] = sprintf('mapped_target.%s = %s.%s', $name, $alias, $field);
        }
        $rows = array_map(fn(MappedKey $key): array => array_map(fn(string $column): mixed => $this->encodeColumnValue(
            $column,
            $key->value($column),
        ), $columns), $keys);
        $params = [];
        if ([] === $columnTypes) {
            $tuples = ['(NULL::bigint, ' . implode(', ', $types) . ')'];
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            foreach ($rows as $index => $row) {
                $tuples[] = sprintf('(%d, %s)', $index + 1, $placeholders);
                array_push($params, ...$row);
            }
            $source = sprintf(
                '(VALUES %s) AS %s (position, %s)',
                implode(', ', $tuples),
                $alias,
                implode(', ', $fields),
            );

            return [$source, implode(' AND ', $matches), $params];
        }

        // Text arrays keep whole key values together, including values whose physical type is itself an array.
        $codec = new ArrayCodec();
        $select = [];
        foreach ($columns as $index => $column) {
            $field = $fields[$index];
            $select[] = sprintf('packed.%1$s::%2$s AS %1$s', $field, $columnTypes[$column]);
            $params[] = $codec->encode(array_map(
                static fn(mixed $value): ?string => null === $value ? null : (string) $value,
                array_column($rows, $index),
            ));
        }

        $source = sprintf(
            '(SELECT packed.position, %s FROM unnest(%s) WITH ORDINALITY AS packed (%s, position)) AS %s',
            implode(', ', $select),
            implode(', ', array_fill(0, count($columns), '?::text[]')),
            implode(', ', $fields),
            $alias,
        );

        return [$source, implode(' AND ', $matches), $params];
    }

    /** @return array<string, string> */
    private function lockColumnTypes(): array
    {
        $columns = $this->connection->fetchAllNumeric('SELECT attname, pg_catalog.format_type(atttypid, -1) FROM pg_catalog.pg_attribute '
        . 'WHERE attrelid = ?::pg_catalog.regclass AND attnum > 0 AND NOT attisdropped', [$this->sql->table]);
        $types = [];
        foreach ($columns as [$column, $type]) {
            $types[(string) $column] = (string) $type;
        }

        return $types;
    }

    /**
     * Checks the rows that are only expected: present rows with their expected columns, locked FOR SHARE until the
     * transaction ends, and absent rows, whose keys lockAbsentKeys() holds.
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
            $matched = $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT 1 FROM %s WHERE %s ORDER BY %s FOR SHARE',
                    $this->sql->table,
                    implode(' OR ', $branches),
                    $this->sql->keyList,
                ),
                $params,
            );
            if (count($matched) !== count($present)) {
                throw new ConcurrencyException(sprintf(
                    'Row expectation failed for table "%s": %d of %d expected rows changed.',
                    $this->tableName,
                    count($present) - count($matched),
                    count($present),
                ));
            }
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
            $existing = (int) $this->connection->fetchOne(
                sprintf(
                    'SELECT count(*) FROM %s WHERE %s',
                    $this->sql->table,
                    implode(' OR ', array_fill(0, count($absent), '(' . $this->sql->keyPredicate . ')')),
                ),
                $params,
            );
            if (0 !== $existing) {
                throw new ConcurrencyException(sprintf(
                    'Row expectation failed for table "%s": %d expected absent rows exist.',
                    $this->tableName,
                    $existing,
                ));
            }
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
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [
            $this->tableName,
            $this->membershipLockKey($membership),
        ]);

        $this->assertMatchingMembership($membership, $this->rows($this->keyColumns(), $membership->owner));
    }

    /** @param list<RowMembershipPlan> $batch */
    private function assertExpectedOwnerRows(array $batch): void
    {
        // Lock in plan order. A separate read takes its snapshot after any lock wait under READ COMMITTED.
        $this->connection->executeQuery(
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
        $stored = $this->connection->fetchAllNumeric(
            sprintf(
                'SELECT requested.position, %s FROM (VALUES %s) AS requested (%s) JOIN %s AS mapped_target ON %s',
                $projection,
                implode(', ', $tuples),
                implode(', ', $aliases),
                $this->sql->table,
                implode(' AND ', $predicates),
            ),
            $params,
        );

        $rowsByPosition = [];
        foreach ($stored as $row) {
            $position = (int) array_shift($row);
            $key = $this->keyFromRow($this->decodeRow(array_combine($this->keyColumns, $row)));
            $rowsByPosition[$position][] = new MappedRow($key, []);
        }
        foreach ($batch as $position => $membership) {
            $this->assertMatchingMembership($membership, $rowsByPosition[$position] ?? []);
        }
    }

    private function membershipLockKey(RowMembershipPlan $membership): string
    {
        return json_encode([$this->keyColumns, $membership->owner?->values], JSON_THROW_ON_ERROR);
    }

    /** @param list<MappedRow> $rows */
    private function assertMatchingMembership(RowMembershipPlan $membership, array $rows): void
    {
        if (!$membership->matchesExpectedRows($rows)) {
            throw new ConcurrencyException(sprintf(
                'Row-set expectation failed for table "%s": row keys changed.',
                $this->tableName,
            ));
        }
    }

    private function flushDelete(RowUpdatePlan $update): void
    {
        [$where, $params] = $this->conditionalWhere($update);
        $affected = $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE %s', $this->sql->table, implode(' AND ', $where)),
            $params,
        );

        if (1 !== $affected) {
            throw $this->concurrency('Conditional delete failed', $update);
        }
    }

    private function flushInsert(RowUpdatePlan $update): void
    {
        [$columns, $params] = $this->insertValues($update);
        $affected = $this->connection->executeStatement(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO NOTHING',
                $this->sql->table,
                implode(', ', array_map($this->quoteColumn(...), $columns)),
                implode(', ', array_fill(0, count($columns), '?')),
                $this->sql->keyList,
            ),
            $params,
        );

        if (1 !== $affected) {
            throw $this->concurrency('Insert failed because the row already exists', $update);
        }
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
        [$where, $whereParams] = $this->conditionalWhere($update);
        array_push($params, ...$whereParams);

        $affected = $this->connection->executeStatement(
            sprintf('UPDATE %s SET %s WHERE %s', $this->sql->table, implode(', ', $set), implode(' AND ', $where)),
            $params,
        );

        if (1 !== $affected) {
            throw $this->concurrency('Conditional update failed', $update);
        }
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

        return [$where, $params];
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
            $row[$column] = $this->mapping->column($column)->decode($value);
        }

        return $row;
    }

    private function assertKey(MappedKey $key): void
    {
        $key->assertColumns($this->keyColumns());
    }

    private function concurrency(string $message, RowUpdatePlan $update): ConcurrencyException
    {
        return new ConcurrencyException(sprintf(
            '%s for table "%s" and key %s.',
            $message,
            $this->tableName,
            $update->key,
        ));
    }
}
