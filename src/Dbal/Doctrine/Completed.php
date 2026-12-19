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
        private int $group,
        private mixed $value,
    ) {}

    public function await(): mixed
    {
        $this->pipeline->await($this->group);
        return $this->value;
    }

    public function then(callable $callback): Future
    {
        return $this->pipeline->apply($this->group, $callback, $this->value);
    }
}
