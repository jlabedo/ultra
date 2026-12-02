<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Attribute;

use Ultra\MappedTable\MappedTableUnitOfWork;

/** Activate a Schema table as a shared row set during Symfony compilation. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class MapTable
{
    public function __construct(
        public string $table,
        public ?string $serviceId = null,
        public string $unitOfWork = MappedTableUnitOfWork::class,
        public bool $singleWriter = false,
    ) {}
}
