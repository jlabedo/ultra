<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use InvalidArgumentException;
use IteratorAggregate;
use stdClass;
use Traversable;
use Ultra\Postgres\Internal\RowSet;

use function count;

/** @implements IteratorAggregate<int, mixed> */
class Result implements IteratorAggregate, Rows
{
    public const int FETCH_ASSOC = 2;
    public const int FETCH_NUM = 3;
    public const int FETCH_BOTH = 4;
    public const int FETCH_OBJ = 5;
    public const int FETCH_BOUND = 6;
    public const int FETCH_COLUMN = 7;
    public const int FETCH_KEY_PAIR = 12;

    private int $position = 0;
    private int $column = 0;

    /** @var array<int|string, mixed> */
    private array $bindings = [];

    /** @internal */
    public function __construct(
        private RowSet $set,
        protected int $mode = self::FETCH_ASSOC,
    ) {}

    final protected function resetRows(RowSet $set): void
    {
        $this->set = $set;
        $this->position = 0;
    }

    public function fetchNumeric(): array|false
    {
        return $this->fetch(self::FETCH_NUM);
    }

    public function fetchAssociative(): array|false
    {
        return $this->fetch(self::FETCH_ASSOC);
    }

    public function fetchOne(): mixed
    {
        return $this->fetchColumn();
    }

    public function fetchAllNumeric(): array
    {
        return $this->fetchAll(self::FETCH_NUM);
    }

    public function fetchAllAssociative(): array
    {
        return $this->fetchAll(self::FETCH_ASSOC);
    }

    public function fetchFirstColumn(): array
    {
        return $this->fetchAll(self::FETCH_COLUMN);
    }

    public function rowCount(): int
    {
        return $this->set->rowCount();
    }

    public function columnCount(): int
    {
        return count($this->set->columns->names);
    }

    /** @return array<string, int|string>|false */
    public function getColumnMeta(int $column): array|false
    {
        return $this->set->columns->metadata[$column] ?? false;
    }

    /** @internal */
    public static function checkMode(int $mode): void
    {
        if ($mode < self::FETCH_ASSOC || $mode > self::FETCH_COLUMN) {
            throw new InvalidArgumentException('Unsupported fetch mode.');
        }
    }

    public function setFetchMode(int $mode, int $column = 0): bool
    {
        self::checkMode($mode);
        $this->mode = $mode;
        $this->column = $column;

        return true;
    }

    public function bindColumn(int|string $column, mixed &$variable): bool
    {
        $this->bindings[$column] = &$variable;

        return true;
    }

    /** @return ($mode is 3 ? list<mixed>|false : ($mode is 2 ? array<string, mixed>|false : mixed)) */
    public function fetch(int $mode = 0): mixed
    {
        if (!isset($this->set->rows[$this->position])) {
            return false;
        }

        $mode = 0 === $mode ? $this->mode : $mode;
        $row = $this->set->rows[$this->position++];
        $columns = $this->set->columns;
        if ([] === $this->bindings) {
            if (self::FETCH_COLUMN === $mode) {
                return $columns->decodeColumn($row, $this->column);
            }
            if (self::FETCH_ASSOC === $mode || self::FETCH_NUM === $mode) {
                return $columns->decode($row, self::FETCH_ASSOC === $mode);
            }
        }

        $values = $columns->decode($row);
        $names = $columns->names;
        foreach ($this->bindings as $key => &$variable) {
            $index = is_int($key) ? $key - 1 : array_search($key, $names, true);
            $variable = false === $index ? null : $values[$index] ?? null;
        }

        return match ($mode) {
            self::FETCH_NUM => $values,
            self::FETCH_ASSOC => array_combine($names, $values),
            self::FETCH_BOTH => $values + array_combine($names, $values),
            self::FETCH_OBJ => (object) array_combine($names, $values),
            self::FETCH_BOUND => true,
            self::FETCH_COLUMN => $values[$this->column] ?? null,
            default => throw new InvalidArgumentException('Unsupported fetch mode.'),
        };
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if ([] !== $this->bindings) {
            $row = $this->fetch(self::FETCH_NUM);

            return false === $row ? false : $row[$column] ?? null;
        }
        if (!isset($this->set->rows[$this->position])) {
            return false;
        }

        return $this->set->columns->decodeColumn($this->set->rows[$this->position++], $column);
    }

    public function fetchObject(): stdClass|false
    {
        $row = $this->fetch(self::FETCH_ASSOC);

        return false === $row ? false : (object) $row;
    }

    /**
     * @return ($mode is 3 ? list<list<mixed>> : ($mode is 2 ? list<array<string, mixed>> :
     *     ($mode is 7 ? list<mixed> : array<array-key, mixed>)))
     */
    public function fetchAll(int $mode = 0, int $column = 0): array
    {
        if (0 === $mode) {
            $mode = $this->mode;
            $column = $this->column;
        }
        if ([] === $this->bindings) {
            $columns = $this->set->columns;
            $data = $this->set->rows;
            if (self::FETCH_COLUMN === $mode) {
                $rows = $columns->decodeColumnValues($data, $this->position, $column);
                $this->position = count($data);

                return $rows;
            }
            if (self::FETCH_ASSOC === $mode || self::FETCH_NUM === $mode) {
                $associative = self::FETCH_ASSOC === $mode;
                if (null !== ($format = $columns->format($associative))) {
                    $rows = $format->unpackAll($data, $this->position);
                    $this->position = count($data);

                    return $rows;
                }

                $rows = [];
                for ($i = $this->position; isset($data[$i]); ++$i) {
                    $rows[] = $columns->decode($data[$i], $associative);
                }
                $this->position = $i;

                return $rows;
            }
        }
        $rows = [];
        while (isset($this->set->rows[$this->position])) {
            if (self::FETCH_KEY_PAIR === $mode) {
                if (2 !== $this->columnCount()) {
                    throw new InvalidArgumentException('FETCH_KEY_PAIR requires two columns.');
                }
                /** @var array{array-key, mixed} $pair */
                $pair = $this->fetch(self::FETCH_NUM);
                $rows[$pair[0]] = $pair[1];
            } elseif (self::FETCH_COLUMN === $mode) {
                $rows[] = $this->fetchColumn($column);
            } else {
                $rows[] = $this->fetch($mode);
            }
        }

        return $rows;
    }

    public function nextRowset(): bool
    {
        if (null === $this->set->next) {
            return false;
        }
        $this->resetRows($this->set->next);

        return true;
    }

    public function closeCursor(): bool
    {
        static $empty = new RowSet();
        $this->resetRows($empty);

        return true;
    }

    public function getIterator(): Traversable
    {
        while (isset($this->set->rows[$this->position])) {
            yield $this->fetch();
        }
    }
}
