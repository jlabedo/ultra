<?php

declare(strict_types=1);

namespace Ultra\Mapper\Attribute;

use Ultra\Mapper\MappingDirection;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Mappable
{
    public function __construct(
        public MappingDirection $direction = MappingDirection::Both,
    ) {}
}
