<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception\InvalidColumnIndex;
use Ultra\Postgres\Result as Rows;

/** @internal */
final class Result extends Rows implements DriverResult
{
    public function fetchNumeric(): array|false
    {
        return $this->fetch(Rows::FETCH_NUM);
    }

    public function fetchAssociative(): array|false
    {
        return $this->fetch(Rows::FETCH_ASSOC);
    }

    public function fetchOne(): mixed
    {
        return $this->fetchColumn();
    }

    public function fetchAllNumeric(): array
    {
        return $this->fetchAll(Rows::FETCH_NUM);
    }

    public function fetchAllAssociative(): array
    {
        return $this->fetchAll(Rows::FETCH_ASSOC);
    }

    public function fetchFirstColumn(): array
    {
        return $this->fetchAll(Rows::FETCH_COLUMN);
    }

    public function getColumnName(int $index): string
    {
        $meta = $this->getColumnMeta($index);
        if (false === $meta) {
            throw InvalidColumnIndex::new($index);
        }

        return (string) $meta['name'];
    }

    public function free(): void
    {
        $this->closeCursor();
    }
}
