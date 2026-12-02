<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

/** @internal The SQL shared by a batch and the values supplied by one row. */
final readonly class PostgresUpdateExpressions
{
    /**
     * @param array<string, string> $assignments SQL expressions by target column.
     * @param list<string> $predicates SQL expressions for optimistic expectations.
     * @param array<string, string> $placeholders Typed placeholders by incoming value alias.
     * @param list<mixed> $values
     */
    public function __construct(
        public array $assignments,
        public array $predicates,
        public array $placeholders,
        public array $values,
    ) {}
}
