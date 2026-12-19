<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Ultra\Dbal\Result as Contract;
use Ultra\Postgres\Result as Rows;

/** @internal */
final readonly class Result implements Contract
{
    public function __construct(
        private Rows $rows,
    ) {}

    public function fetchOne(): mixed
    {
        return $this->rows->fetchColumn();
    }

    public function fetchAssociative(): array|false
    {
        return $this->rows->fetch(Rows::FETCH_ASSOC);
    }

    public function fetchAllAssociative(): array
    {
        return $this->rows->fetchAll(Rows::FETCH_ASSOC);
    }

    public function fetchAllNumeric(): array
    {
        return $this->rows->fetchAll(Rows::FETCH_NUM);
    }
}
