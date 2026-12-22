<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** Declares a BatchedRowSet on a schema table. */
final readonly class BatchedRowMapping
{
    /**
     * @param list<string> $scope Physical column names required alongside the mapped key.
     * @param ?string $owner Foreign key name defining a collection and its persistence dependency.
     * @param list<string> $ownerColumns Column IDs for a collection without a persistence dependency.
     * @param list<string>|null $key Stable column IDs whose uniqueness the caller guarantees. Defaults to the primary key.
     * @param bool $mergeWrites Disable when triggers or undeclared constraints must see intermediate writes.
     */
    public function __construct(
        public array $scope = [],
        public ?string $owner = null,
        public array $ownerColumns = [],
        public bool $singleWriter = false,
        public ?array $key = null,
        public bool $mergeWrites = true,
    ) {
        if (null !== $owner && [] !== $ownerColumns) {
            throw new \InvalidArgumentException('Choose a foreign-key owner or owner columns for a table.');
        }
    }
}
