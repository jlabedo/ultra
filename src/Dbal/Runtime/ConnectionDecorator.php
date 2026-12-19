<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use Ultra\Transaction\TransactionManager;

abstract class ConnectionDecorator implements Connection
{
    public function __construct(
        protected readonly Connection $inner,
    ) {}

    public function transactions(): TransactionManager
    {
        return $this->inner->transactions();
    }

    public function atomic(callable $work): mixed
    {
        return $this->inner->atomic($work);
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function pipeline(callable $work): mixed
    {
        return $this->inner->pipeline($work);
    }
}
