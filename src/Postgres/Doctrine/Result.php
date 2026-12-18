<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception\InvalidColumnIndex;
use Ultra\Postgres\Result as Rows;

/** @internal */
final readonly class Result implements DriverResult
{
    public function __construct(
        private Rows $rows,
    ) {}

    public function fetchNumeric(): array|false
    {
        return $this->rows->fetch(Rows::FETCH_NUM);
    }

    public function fetchAssociative(): array|false
    {
        return $this->rows->fetch(Rows::FETCH_ASSOC);
    }

    public function fetchOne(): mixed
    {
        return $this->rows->fetchColumn();
    }

    public function fetchAllNumeric(): array
    {
        return $this->rows->fetchAll(Rows::FETCH_NUM);
    }

    public function fetchAllAssociative(): array
    {
        return $this->rows->fetchAll(Rows::FETCH_ASSOC);
    }

    public function fetchFirstColumn(): array
    {
        return $this->rows->fetchAll(Rows::FETCH_COLUMN);
    }

    public function rowCount(): int
    {
        return $this->rows->rowCount();
    }

    public function columnCount(): int
    {
        return $this->rows->columnCount();
    }

    public function getColumnName(int $index): string
    {
        $meta = $this->rows->getColumnMeta($index);
        if (false === $meta) {
            throw InvalidColumnIndex::new($index);
        }

        return (string) $meta['name'];
    }

    public function free(): void
    {
        $this->rows->closeCursor();
    }
}
