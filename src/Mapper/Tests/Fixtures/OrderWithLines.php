<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests\Fixtures;

final readonly class OrderWithLines
{
    /** @param list<OrderLine> $lines */
    public function __construct(
        public array $lines,
    ) {}
}

final readonly class OrderLine
{
    public function __construct(
        public string $sku,
    ) {}
}
