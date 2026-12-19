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
        private mixed $value,
    ) {}

    public function await(): mixed
    {
        return $this->value;
    }

    public function then(callable $callback): Future
    {
        return new self($this->pipeline, $this->pipeline->apply($callback, $this->value));
    }
}
