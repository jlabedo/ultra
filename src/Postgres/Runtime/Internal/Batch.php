<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Throwable;

/** @internal A shared outcome lets settled futures drop the connection and other results. */
final class Batch
{
    public bool $observed = false;
    public ?Throwable $failure = null;

    public function __construct(
        public ?Pipeline $pipeline,
    ) {}
}
