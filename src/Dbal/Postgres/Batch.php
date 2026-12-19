<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Throwable;

/** @internal A shared outcome lets settled futures drop the connection and other results. */
final class Batch
{
    public ?Throwable $failure = null;

    public function __construct(
        public ?Pipeline $pipeline,
    ) {}
}
