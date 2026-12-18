<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Attribute;

/** Activate a Schema table as a shared row set during Symfony compilation. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class MapTable
{
    /** @param list<string> $scope */
    public function __construct(
        public string $tableId,
        public ?string $serviceId = null,
        public bool $singleWriter = false,
        public array $scope = [],
    ) {}
}
