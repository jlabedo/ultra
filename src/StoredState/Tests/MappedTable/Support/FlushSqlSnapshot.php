<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Support;

use Ultra\Testing\SqlTraceEntry;

/** Renders the statements and transaction calls captured during a flush. */
final class FlushSqlSnapshot
{
    /** @param list<SqlTraceEntry> $entries */
    public static function render(array $entries): string
    {
        $blocks = [];
        foreach ($entries as $entry) {
            if ('flush' !== $entry->phase) {
                continue;
            }

            $lines = [sprintf('-- %02d %s', count($blocks) + 1, strtoupper($entry->operation))];
            if (null !== $entry->sql) {
                $lines[] = self::formatSql($entry->sql);
            }
            foreach ($entry->parameters as $position => $value) {
                $lines[] = sprintf(
                    '-- Bind %s [%s] %s',
                    $position,
                    $entry->types[$position]->name,
                    json_encode(
                        $value,
                        JSON_THROW_ON_ERROR
                        | JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES
                        | JSON_PRESERVE_ZERO_FRACTION,
                    ),
                );
            }
            if (null !== $entry->errorClass) {
                $lines[] = '-- Error ' . $entry->errorClass;
            }
            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks) . "\n";
    }

    private static function formatSql(string $sql): string
    {
        // Keep quoted tokens intact. Block comments can nest in PostgreSQL, so leave those statements verbatim.
        if (str_contains($sql, '/*')) {
            return $sql;
        }

        $breakpoints = <<<'REGEX'
            ~
            (?: "(?:[^"]|"")*" | \b[Ee]'(?:[^'\\]|''|\\.)*' | '(?:[^']|'')*'
              | (?<tag>\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$).*?\k<tag> | --[^\r\n]* )(*SKIP)(*F)
            | \h+(?=(?:AND|ELSE|RETURNING|SELECT|SET|THEN|VALUES|WHEN|WHERE)\b)
            | \h+(?=\(VALUES\b)
            | (?<=,)\h+(?=\()
            ~xs
            REGEX;

        return preg_replace($breakpoints, "\n    ", $sql) ?? throw new \RuntimeException(preg_last_error_msg());
    }
}
