<?php

declare(strict_types=1);

namespace Ultra\Coordination\Attribute;

use Ultra\Coordination\Refresh\RefreshWorker;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class MaterializedView
{
    public function __construct(
        public string $id,
        public string $worker = RefreshWorker::class,
    ) {}
}
