<?php

declare(strict_types=1);

namespace Ultra\Dbal;

/** PostgreSQL identifiers and text parameters shared by both adapters. */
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
            if (is_float($value)) {
                $params[$index] = (string) $value;
            } elseif (is_bool($value)) {
                $params[$index] = $value ? 't' : 'f';
            }
        }

        return $params;
    }
}
