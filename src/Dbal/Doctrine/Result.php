<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Doctrine\DBAL\Result as Rows;
use Ultra\Dbal\Result as Contract;

/** @internal */
final readonly class Result implements Contract
{
    public function __construct(
        private Rows $rows,
    ) {}

    public function fetchOne(): mixed
    {
        return $this->rows->fetchOne();
    }

    public function fetchAssociative(): array|false
    {
        return $this->rows->fetchAssociative();
    }

    public function fetchAllAssociative(): array
    {
        return $this->rows->fetchAllAssociative();
    }

    public function fetchAllNumeric(): array
    {
        return $this->rows->fetchAllNumeric();
    }
}
