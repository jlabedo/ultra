<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\JsonbCodec;
use Ultra\Schema\Codec\TextCodec;

/** @internal Immutable metadata validated by the row set definition. */
readonly class MappedRowSetMetadata
{
    /** @var array<string, mixed> */
    private array $defaults;
    /** @var list<string> */
    private array $encodedDefaults;
    /** @var list<string> Columns whose omission requires checking the insert candidate. */
    public array $insertChecks;

    /**
     * @param array<string, MappedColumn> $columns
     * @param array<string, true> $scopeColumnSet
     * @param list<string> $unscopedKey Mapped identity before adding scope columns.
     * @param array<string, true> $incrementableColumnSet
     * @param list<string> $scopeColumns
     * @param list<string> $foreignKeyTargets Other tables referenced by immediate foreign keys.
     * @param list<string> $keyColumns Primary key and immutable scope columns in canonical order.
     * @param list<string> $ownerColumns Canonical column order.
     * @param list<string> $columnNames
     * @param list<string> $nonKeyColumns
     * @param array<string, true> $keyColumnSet
     * @param array<string, true> $ownerColumnSet
     */
    public function __construct(
        public string $table,
        public array $columns,
        public array $keyColumns,
        public array $ownerColumns,
        public ?MappedRowSetOwner $owner,
        public array $columnNames,
        public array $nonKeyColumns,
        public array $keyColumnSet,
        public array $ownerColumnSet,
        public RowWriteMode $writeMode,
        public array $scopeColumns,
        public array $foreignKeyTargets,
        public array $scopeColumnSet,
        public array $unscopedKey,
        public array $incrementableColumnSet,
        public bool $mergeWrites,
    ) {
        // Recognize SQL constants once. Keep encoded values until a row actually needs them.
        $defaults = [];
        $encoded = [];
        foreach ($this->nonKeyColumns as $name) {
            $column = $this->columns[$name];
            $parts = [];
            $sql = trim($column->defaultExpression ?? '');
            if ('' === $sql || 'NULL' === strtoupper($sql)) {
                if ($column->nullable) {
                    $defaults[$name] = null;
                }
            } elseif ($column->codec instanceof IntegerCodec && preg_match('/^[+-]?[0-9]+$/D', $sql)) {
                $defaults[$name] = $sql;
                $encoded[] = $name;
            } elseif ($column->codec instanceof BooleanCodec && in_array(strtolower($sql), ['true', 'false'], true)) {
                $defaults[$name] = 'true' === strtolower($sql);
            } elseif (
                ($column->codec instanceof TextCodec || $column->codec instanceof JsonbCodec)
                && preg_match("/^'((?:[^']|'')*)'(?:::jsonb)?$/Di", $sql, $parts)
            ) {
                $defaults[$name] = str_replace("''", "'", $parts[1]);
                $encoded[] = $name;
            }
        }
        $this->defaults = $defaults;
        $this->encodedDefaults = $encoded;
        $this->insertChecks = array_keys(array_diff_key(array_fill_keys($nonKeyColumns, true), $defaults));
    }

    /** @return array<string, mixed> Each row receives its own mutable defaults. */
    public function creationDefaults(): array
    {
        $values = $this->defaults;
        foreach ($this->encodedDefaults as $name) {
            $column = $this->columns[$name];
            $values[$name] = $column->codec instanceof IntegerCodec
                ? $column->key($values[$name])
                : $column->decode($values[$name]);
        }
        return $values;
    }

    /** @return class-string<BatchedRowSet|OptimisticRowSet> */
    public function rowSetClass(): string
    {
        return $this->writeMode->isOptimistic() ? OptimisticRowSet::class : BatchedRowSet::class;
    }

    /** Validate the final plan before the adapter checks storage or applies writes. */
    public function assertAbsenceChecksSupported(RowSetUpdatePlan $plan): void
    {
        if (RowWriteMode::OptimisticWithAbsenceChecks === $this->writeMode) {
            return;
        }

        foreach ($plan->rowUpdates as $update) {
            if (!$update->writes() && RowUpdatePlan::EXPECTED_ABSENT === $update->expectedPresence) {
                throw new \LogicException(sprintf(
                    'Check-only absence observations are disabled for table "%s". Set protectAbsentKeys: true on its OptimisticRowMapping.',
                    $this->table,
                ));
            }
        }
    }

    /** @param array<array-key, mixed>|MappedKey $values */
    public function key(array|MappedKey $values): MappedKey
    {
        return $this->canonicalKey($values, $this->keyColumns);
    }

    /** @param array<string, mixed> $values */
    public function scope(array $values): MappedKey
    {
        return $this->canonicalKey($values, $this->scopeColumns);
    }

    /** @param array<array-key, mixed>|MappedKey $values */
    public function owner(array|MappedKey $values): MappedKey
    {
        if ([] === $this->ownerColumns) {
            throw new \LogicException('This mapped row set has no declared owner.');
        }

        return $this->canonicalKey($values, $this->ownerColumns);
    }

    /**
     * @param array<array-key, mixed>|MappedKey $values
     * @param list<string> $columns
     */
    private function canonicalKey(array|MappedKey $values, array $columns): MappedKey
    {
        $input = $values instanceof MappedKey ? $values->values : $values;
        if (count($input) !== count($columns)) {
            throw new \InvalidArgumentException('Mapped key columns must match the declared key.');
        }
        $key = [];
        foreach ($columns as $name) {
            if (!array_key_exists($name, $input)) {
                throw new \InvalidArgumentException('Mapped key columns must match the declared key.');
            }
            $key[$name] = $this->keyValue($name, $input[$name]);
        }
        // An existing key is already sorted. Reuse it if the codecs preserved every value.
        return $values instanceof MappedKey && $input === $key ? $values : new MappedKey($key);
    }

    /** @internal Apply the same column identity to row keys, owner keys and key expectations. */
    public function keyValue(string $name, mixed $value): int|string
    {
        $column = $this->column($name);
        try {
            return $column->key($value);
        } catch (\InvalidArgumentException $exception) {
            throw new \InvalidArgumentException(
                sprintf('Invalid key for mapped column "%s.%s". %s', $this->table, $name, $exception->getMessage()),
                previous: $exception,
            );
        }
    }

    public function withoutScope(MappedKey $key): MappedKey
    {
        return [] === $this->scopeColumns ? $key : new MappedKey(array_diff_key($key->values, $this->scopeColumnSet));
    }

    public function ownerKey(MappedKey $key): MappedKey
    {
        return new MappedKey(array_intersect_key($key->values, $this->ownerColumnSet));
    }

    public function normalizeValue(string $name, mixed $value): mixed
    {
        $column = $this->column($name);
        try {
            return $column->normalize($value);
        } catch (\InvalidArgumentException $exception) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Column "%s" in mapped table "%s" expects %s%s, got %s. %s',
                    $name,
                    $this->table,
                    $column->type ?? 'a scalar value',
                    false !== $column->nullable ? ' or null' : '',
                    get_debug_type($value),
                    $exception->getMessage(),
                ),
                previous: $exception,
            );
        }
    }

    public function normalizeWritableValue(string $name, mixed $value): mixed
    {
        if (isset($this->keyColumnSet[$name])) {
            throw new \InvalidArgumentException(sprintf('Mapped key column "%s" cannot be written.', $name));
        }

        return $this->normalizeValue($name, $value);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function copyValues(array $values): array
    {
        $copy = [];
        foreach ($values as $column => $value) {
            $copy[$column] = is_scalar($value) && isset($this->columns[$column])
                ? $value
                : $this->column($column)->copy($value);
        }

        return $copy;
    }

    public function column(string $name): MappedColumn
    {
        return (
            $this->columns[$name] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown column "%s" in mapped table "%s".',
                $name,
                $this->table,
            ))
        );
    }
}
