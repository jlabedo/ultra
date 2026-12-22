<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\RowWriteMode;

/** @internal One PostgreSQL statement. The caller has already checked shape and key independence. */
final class PostgresWriteBatch
{
    public const int MAX_PARAMETERS = 65_535;
    private const int MAX_COMPLEX_ROWS = 256;

    /** @var list<RowUpdatePlan> */
    public private(set) array $rows = [];
    /** @var list<PostgresUpdateExpressions> */
    public private(set) array $expressions = [];

    private int $parameters = 0;
    private int $limit = PHP_INT_MAX;
    /** @var list<string>|null */
    private ?array $insertColumns = null;

    public function __construct(
        private readonly RowWriteMode $mode,
        RowUpdatePlan $first,
        ?PostgresUpdateExpressions $expressions,
    ) {
        $this->tryAppend($first, $expressions);
    }

    public function tryAppend(RowUpdatePlan $row, ?PostgresUpdateExpressions $expressions): bool
    {
        $size = count($this->rows);
        if ($size >= $this->limit) {
            return false;
        }

        $update = RowUpdatePlan::MODE_UPDATE === $row->mode;
        $parameters = count($row->key->values);
        if (RowUpdatePlan::MODE_DELETE !== $row->mode) {
            $parameters += count($row->setColumns) + count($row->increments) + count($row->initialValues);
        }

        if ($update) {
            $parameters += count($row->expectedColumns) + count($expressions->values ?? []);
            if ([] === $row->increments || null !== $expressions) {
                $this->limit = self::MAX_COMPLEX_ROWS;
            }
        } elseif (RowUpdatePlan::MODE_INSERT === $row->mode) {
            $columns = array_keys($row->setColumns + $row->increments + $row->initialValues);
            if (RowWriteMode::Batched === $this->mode) {
                sort($columns, SORT_STRING);
            }
            $this->insertColumns ??= $columns;
            if ($columns !== $this->insertColumns) {
                $this->limit = self::MAX_COMPLEX_ROWS;
            }
        } elseif (RowUpdatePlan::MODE_DELETE === $row->mode || RowUpdatePlan::MODE_REPLACE === $row->mode) {
            // A replacement runs separate DELETE and INSERT statements.
            $parameters = max($parameters, count($row->key->values) + count($row->expectedColumns));
            if ([] !== $row->expectedColumns) {
                $this->limit = self::MAX_COMPLEX_ROWS;
            }
        } elseif (0 === $size) {
            // ON CONFLICT binds one shared expression after all the insert candidates.
            $parameters += count($expressions->values ?? []);
        }

        if ($size >= $this->limit || 0 !== $size && ($this->parameters + $parameters) > self::MAX_PARAMETERS) {
            return false;
        }
        $this->parameters += $parameters;
        $this->rows[] = $row;
        if (null !== $expressions && ($update || 0 === $size)) {
            $this->expressions[] = $expressions;
        }
        return true;
    }
}
