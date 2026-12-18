<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Ultra\EventStore\StreamQueryBranch;

/** @internal Exact alternatives that differ along at most one dimension. */
final readonly class IdentifierPartition
{
    /**
     * @param array<array-key, string> $common
     * @param list<string> $eventTypes
     */
    private function __construct(
        public string $name,
        public array $common,
        public array $eventTypes,
    ) {}

    /** @param list<StreamQueryBranch> $branches */
    public static function detect(array $branches): ?self
    {
        $first = $branches[0] ?? null;
        if (null === $first || [] === $first->domainIdentifiers) {
            return null;
        }

        // PHP converts numeric dimension names to integer array keys.
        /** @var array<array-key, string> $ids */
        $ids = $first->domainIdentifiers;
        $width = count($ids);
        $name = 1 === $width ? array_key_first($ids) : null;
        foreach ($branches as $branch) {
            if (
                null !== $branch->requiredDimension
                || $first->eventTypes !== $branch->eventTypes
                || $width !== count($branch->domainIdentifiers)
            ) {
                return null;
            }

            foreach ($ids as $key => $value) {
                if (!isset($branch->domainIdentifiers[$key])) {
                    return null;
                }
                if ($branch->domainIdentifiers[$key] === $value) {
                    continue;
                }
                if (null !== $name && $name !== $key) {
                    // Combining two varying dimensions would admit pairs outside the original branches.
                    return null;
                }
                $name = $key;
            }
        }

        // Identical compound branches offer no natural identifier to drive an ordered scan.
        if (null === $name) {
            return null;
        }
        unset($ids[$name]);

        return new self((string) $name, $ids, $first->eventTypes);
    }
}
