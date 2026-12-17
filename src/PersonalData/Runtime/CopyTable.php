<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

/** Erasing any referenced version deletes the row, or clears just the named columns. */
final readonly class CopyTable
{
    /**
     * @param array<array-key, string> $references Nonempty list of UUID columns.
     * @param array<array-key, string> $clear List of nullable columns.
     */
    public function __construct(
        public string $table,
        public array $references,
        public array $clear = [],
    ) {
        foreach ([$table, ...$references, ...$clear] as $name) {
            if (1 !== preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name)) {
                throw new \InvalidArgumentException('Invalid copy table or column name.');
            }
        }
        if ([] === $references || !array_is_list($references) || !array_is_list($clear)) {
            throw new \InvalidArgumentException('List copy columns and at least one reference column.');
        }
    }
}
