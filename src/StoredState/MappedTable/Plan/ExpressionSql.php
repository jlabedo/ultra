<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

/** @internal State shared by all branches of one PostgreSQL assignment. */
final class ExpressionSql
{
    private int $expanded = 0;
    public readonly string $resultColumn;

    /**
     * @param \Closure(string): string $quote
     * @param \Closure(string, mixed): string $bind
     * @param \Closure(string, int|string): string $bindParameter
     * @param array<string, true> $dependencies
     */
    public function __construct(
        public readonly \Closure $quote,
        public readonly \Closure $bind,
        public readonly \Closure $bindParameter,
        array $dependencies,
    ) {
        // A derived table's result cannot shadow an unqualified column of the target row.
        $name = 'mapped_value';
        for ($suffix = 0; isset($dependencies[$name]); ++$suffix) {
            $name = 'mapped_value_' . $suffix;
        }
        $this->resultColumn = $name;
    }

    /** Stop pathological expansion when fallible expressions must stay local to multiple CASE branches. */
    public function visit(): void
    {
        if (++$this->expanded > 65_535) {
            throw new \LengthException(
                'A column expression expanded beyond 65,535 SQL nodes. Split the changes into separate instructions.',
            );
        }
    }
}
