<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine;

use Doctrine\DBAL\Result as Rows;
use Ultra\Postgres\Rows as Contract;

/** @internal */
final class Result implements Contract
{
    private ?Rows $rows;
    private bool $started = false;

    public function __construct(Rows $rows)
    {
        $this->rows = $rows;
    }

    public function fetchOne(): mixed
    {
        $this->started = true;
        return null === $this->rows ? false : $this->rows->fetchOne();
    }

    public function fetchAssociative(): array|false
    {
        $this->started = true;
        return $this->rows?->fetchAssociative() ?? false;
    }

    public function fetchAllAssociative(): array
    {
        $rows = $this->takeRemaining();
        if (null === $rows) {
            return [];
        }

        return $this->started ? iterator_to_array($rows->iterateAssociative(), false) : $rows->fetchAllAssociative();
    }

    public function fetchAllNumeric(): array
    {
        $rows = $this->takeRemaining();
        if (null === $rows) {
            return [];
        }

        return $this->started ? iterator_to_array($rows->iterateNumeric(), false) : $rows->fetchAllNumeric();
    }

    // Doctrine's pgsql bulk reads return the entire result regardless of cursor position.
    // Use them only on an untouched cursor and consume it even if the driver leaves it open.
    private function takeRemaining(): ?Rows
    {
        $rows = $this->rows;
        $this->rows = null;
        return $rows;
    }
}
