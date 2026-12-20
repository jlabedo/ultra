<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine\Internal;

use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception\InvalidColumnIndex;
use Ultra\Postgres\Result as Rows;

/** @internal */
final class Result extends Rows implements DriverResult
{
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
