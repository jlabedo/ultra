<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/**
 * SQL syntax for a ColumnOperation. Only the framework supplies leaf expressions.
 * Bind data through operands(). Function names and operators are application code.
 */
final readonly class PostgresExpression
{
    /**
     * @internal
     * @var list<int> Operand positions in SQL order, including duplicates.
     */
    public array $positions;

    /** @param list<self> $arguments */
    private function __construct(
        private int|string $symbol,
        private array $arguments = [],
        private bool $infix = false,
    ) {
        $this->positions = is_int($symbol)
            ? [$symbol]
            : array_merge(...array_map(static fn(self $argument): array => $argument->positions, $arguments));
    }

    /** @internal Refer to an input by position, never by interpolating its value. */
    public static function operand(int $position): self
    {
        return new self($position);
    }

    /** Call a PostgreSQL function using an unquoted, optionally schema-qualified name. */
    public static function call(string $function, self ...$arguments): self
    {
        if (1 !== preg_match('/\\A[a-zA-Z_][a-zA-Z0-9_]{0,62}(?:\\.[a-zA-Z_][a-zA-Z0-9_]{0,62})?\\z/', $function)) {
            throw new \InvalidArgumentException('Expected a PostgreSQL function name.');
        }

        return new self($function, array_values($arguments));
    }

    public static function binary(self $left, string $operator, self $right): self
    {
        if (!in_array($operator, ['+', '-', '*', '/', '%', '^', '||', '=', '<>', '>', '>=', '<', '<='], true)) {
            throw new \InvalidArgumentException('Unsupported PostgreSQL operator.');
        }

        return new self($operator, [$left, $right], infix: true);
    }

    /**
     * @internal Bind parameters in SQL order, including repeated or reordered operands.
     * @param \Closure(int): string $operand
     */
    public function sql(\Closure $operand): string
    {
        if (is_int($this->symbol)) {
            return $operand($this->symbol);
        }

        $arguments = array_map(static fn(self $argument): string => $argument->sql($operand), $this->arguments);

        return $this->infix
            ? '(' . implode(' ' . $this->symbol . ' ', $arguments) . ')'
            : $this->symbol . '(' . implode(', ', $arguments) . ')';
    }
}
