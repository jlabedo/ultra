<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Ultra\Dbal\Future;

/**
 * @internal Failed and skipped commands share the same failure and never run callbacks.
 * @implements Future<never>
 */
final class Rejected implements Future
{
    public private(set) bool $reported = false;

    public function __construct(
        public readonly \Throwable $failure,
    ) {}

    public function await(): never
    {
        $this->reported = true;
        throw $this->failure;
    }

    public function then(callable $callback): Future
    {
        return $this;
    }
}
