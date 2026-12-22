<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Column;
use Ultra\MappedTable\ColumnOperation;
use Ultra\MappedTable\MergeableColumnOperation;
use Ultra\MappedTable\PostgresExpression;

/** @internal Capture static behavior without retaining the caller's mutable operation. */
final readonly class ColumnOperationMethods
{
    /** @var class-string<ColumnOperation> */
    public string $class;
    /** @var \Closure(list<mixed>): mixed */
    public \Closure $evaluate;
    /** @var \Closure(list<PostgresExpression>): PostgresExpression */
    public \Closure $postgres;
    /** @var (\Closure(list<mixed>, list<mixed>): ?array)|null */
    public ?\Closure $merge;

    /** @param list<mixed> $inputs */
    public function __construct(ColumnOperation $operation, string $target, array $inputs)
    {
        $this->class = $operation::class;
        $this->evaluate = $operation::evaluate(...);
        $this->postgres = $operation::postgres(...);
        // Check the declaration before binding. A reference can resolve to a literal of another type.
        $this->merge = $operation instanceof MergeableColumnOperation
        && ($inputs[0] ?? null) instanceof Column
        && $inputs[0]->name === $target
        && !array_any(
            array_slice($inputs, 1),
            static fn(mixed $arg): bool => (
                $arg instanceof Column
                || $arg instanceof ColumnOperation
                || $arg instanceof BuiltinOperation
            ),
        )
            ? $operation::merge(...)
            : null;
    }
}
