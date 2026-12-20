<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Ultra\Postgres\Future;

/**
 * @internal A value already available in memory.
 * @template T
 * @implements Future<T>
 */
final readonly class Completed implements Future
{
    /** @param T $value */
    public function __construct(
        private mixed $value,
    ) {}

    public function await(): mixed
    {
        return $this->value;
    }

    public function then(callable $callback): Future
    {
        return new self($callback($this->value));
    }
}
