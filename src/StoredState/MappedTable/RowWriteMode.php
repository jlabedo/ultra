<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** @internal The write model and its concurrency policy, resolved when compiling a table. */
enum RowWriteMode
{
    case Batched;
    case Optimistic;
    case OptimisticWithAbsenceChecks;

    public static function forMapping(BatchedRowMapping|OptimisticRowMapping $mapping): self
    {
        if ($mapping instanceof BatchedRowMapping) {
            return self::Batched;
        }

        return $mapping->protectAbsentKeys ? self::OptimisticWithAbsenceChecks : self::Optimistic;
    }

    public function isOptimistic(): bool
    {
        return self::Optimistic === $this || self::OptimisticWithAbsenceChecks === $this;
    }
}
