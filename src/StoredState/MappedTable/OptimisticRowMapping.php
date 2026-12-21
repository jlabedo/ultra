<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** Declares an OptimisticRowSet on a schema table. */
final readonly class OptimisticRowMapping
{
    /**
     * @param list<string> $scope Physical column names required alongside the mapped key.
     * @param ?string $owner Foreign key name defining a collection and its persistence dependency.
     * @param list<string> $ownerColumns Column IDs for a collection without a persistence dependency.
     * @param bool $protectAbsentKeys Allow absence checks at flush even when the key has no pending write.
     * @param list<string>|null $key Stable column IDs whose uniqueness the caller guarantees. Defaults to the primary key.
     */
    public function __construct(
        public array $scope = [],
        public ?string $owner = null,
        public array $ownerColumns = [],
        public bool $protectAbsentKeys = false,
        public ?array $key = null,
    ) {
        if (null !== $owner && [] !== $ownerColumns) {
            throw new \InvalidArgumentException('Choose a foreign-key owner or owner columns for a table.');
        }
    }
}
