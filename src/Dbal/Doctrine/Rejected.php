<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Ultra\Dbal\Future;

/**
 * @internal A failed command propagates its own error through every branch.
 * @implements Future<never>
 */
final readonly class Rejected implements Future
{
    public function __construct(
        private Pipeline $pipeline,
        private \Throwable $failure,
    ) {}

    public function await(): never
    {
        $this->pipeline->observeFailure();
        throw $this->failure;
    }

    public function then(callable $callback): Future
    {
        return $this;
    }
}
