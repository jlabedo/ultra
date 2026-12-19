<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Ultra\Dbal\Future;

/**
 * @internal
 * @template T
 * @implements Future<T>
 */
final readonly class Completed implements Future
{
    /** @param T $value */
    public function __construct(
        private Pipeline $pipeline,
        private int $generation,
        private mixed $value,
        private bool $afterFailure = false,
    ) {}

    public function await(): mixed
    {
        if ($this->afterFailure) {
            $this->pipeline->observeFailure();
        }
        return $this->value;
    }

    public function then(callable $callback): Future
    {
        return $this->pipeline->apply($callback, $this->value, $this->afterFailure, $this->generation);
    }
}
