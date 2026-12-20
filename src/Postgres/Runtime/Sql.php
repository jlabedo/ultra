<?php

declare(strict_types=1);

namespace Ultra\Postgres;

/** Standard double-quoted SQL identifiers and scalar parameters. */
final class Sql
{
    public static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * @param list<mixed> $params
     * @return list<mixed>
     */
    public static function parameters(array $params): array
    {
        foreach ($params as $index => $value) {
            if (!is_float($value)) {
                continue;
            }
            $params[$index] = (string) $value;
        }

        return $params;
    }
}
