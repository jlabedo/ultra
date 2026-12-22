<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/**
 * A deterministic scalar operation. All inputs must be declared in operands().
 * The two static implementations must agree, including for SQL NULL and overflow.
 * Only normalized operands survive submission. Neither implementation receives the row.
 */
interface ColumnOperation
{
    /**
     * Return literals, Column::ref() references, built-in operations or nested ColumnOperation instances.
     * Use Column::ref($target) to include the preceding target value.
     * Literals and the result use the target codec. References use their own codecs.
     *
     * @return list<mixed>
     */
    public function operands(string $target): array;

    /** @param list<mixed> $values Evaluated operands in declaration order. */
    public static function evaluate(array $values): mixed;

    /** @param list<PostgresExpression> $operands SQL operands in declaration order. */
    public static function postgres(array $operands): PostgresExpression;
}
