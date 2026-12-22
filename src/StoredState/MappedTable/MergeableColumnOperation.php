<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/**
 * An operation on its target followed by literal operands.
 * Preserve the result for every starting value where both calls succeed.
 */
interface MergeableColumnOperation extends ColumnOperation
{
    /**
     * Both lists exclude the leading Column::ref($target). Return the combined
     * literal operands for this class, or null to keep the operations separate.
     *
     * @param list<mixed> $previous
     * @param list<mixed> $next
     * @return list<mixed>|null
     */
    public static function merge(array $previous, array $next): ?array;
}
