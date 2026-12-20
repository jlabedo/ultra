<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use Throwable;
use Ultra\Transaction\TransactionManager;

abstract class SessionDecorator implements Session
{
    public function __construct(
        protected readonly Session $inner,
    ) {}

    public function transactions(): TransactionManager
    {
        return $this->inner->transactions();
    }

    public function atomic(callable $work): mixed
    {
        return $this->inner->atomic($work);
    }

    public function query(string $sql, array $params = []): Future
    {
        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Future
    {
        return $this->inner->execute($sql, $params);
    }

    public ?Throwable $pipelineError {
        get => $this->inner->pipelineError;
    }

    public function synchronize(): void
    {
        $this->inner->synchronize();
    }
}
