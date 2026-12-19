<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use Throwable;

abstract class PipelineDecorator implements Pipeline
{
    public ?Throwable $error {
        get => $this->inner->error;
    }

    public function __construct(
        protected readonly Pipeline $inner,
    ) {}

    public function query(string $sql, array $params = []): Future
    {
        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Future
    {
        return $this->inner->execute($sql, $params);
    }

    public function synchronize(): void
    {
        $this->inner->synchronize();
    }
}
