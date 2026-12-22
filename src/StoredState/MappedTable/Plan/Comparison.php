<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedColumn;

/** @internal The SQL operator and its equivalent on normalized column values. */
enum Comparison: string
{
    case Equal = 'IS NOT DISTINCT FROM';
    case NotEqual = 'IS DISTINCT FROM';
    case LessThan = '<';
    case AtMost = '<=';
    case GreaterThan = '>';
    case AtLeast = '>=';

    public function ordered(): bool
    {
        return self::Equal !== $this && self::NotEqual !== $this;
    }

    public function matches(MappedColumn $type, mixed $left, mixed $right): bool
    {
        if (self::Equal === $this) {
            return $type->equivalent($left, $right);
        }
        if (self::NotEqual === $this) {
            return !$type->equivalent($left, $right);
        }
        if (!is_int($left) || !is_int($right)) {
            return false;
        }
        return match ($this) {
            self::LessThan => $left < $right,
            self::AtMost => $left <= $right,
            self::GreaterThan => $left > $right,
            self::AtLeast => $left >= $right,
        };
    }
}
