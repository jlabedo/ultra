<?php

declare(strict_types=1);

namespace Ultra\Sql\Internal;

use InvalidArgumentException;
use Ultra\Sql\Fragment;
use Ultra\Sql\FragmentBuilder;

/** @internal Scan only the template. Child fragments already own their markers. */
final class Template
{
    // Skip PostgreSQL literals, quoted identifiers, comments and escaped question marks.
    private const string SKIP = <<<'REGEX'
        ~
        (?:
            -- [^\r\n]*
          | (?<comment> /\* (?: [^*/]++ | /(?!\*) | \*(?!/) | (?&comment) )* \*/ )
          | [Ee]' (?: [^'\\]++ | \\. | '' )* '
          | ' (?: [^']++ | '' )* '
          | " (?: [^"]++ | "" )* "
          | (?<tag> \$ (?: [a-zA-Z_] [a-zA-Z_0-9]* )? \$ ) .*? \k<tag>
          | ::
        ) (*SKIP)(*FAIL)
        REGEX;

    private const string MARKERS = self::SKIP . <<<'REGEX'
        | \?\? (*SKIP)(*FAIL)
        | \{ (?<name> [a-zA-Z_] [a-zA-Z_0-9]* ) \}
        | \?
        | :[a-zA-Z_]\w* | \$\d+ | [\{\}'"] | /\* | \$[a-zA-Z_0-9]*\$
        ~sx
        REGEX;

    /** A simple query bypasses the driver's parameter parser. */
    public static function unescape(string $sql): string
    {
        return (
            preg_replace(self::SKIP . ' | \?\? ~sx', '?', $sql) ?? throw new InvalidArgumentException(
                preg_last_error_msg(),
            )
        );
    }

    /** @param array<array-key, FragmentBuilder|scalar|null> $arguments */
    public static function compose(string $template, array $arguments, bool $positional): Fragment
    {
        if (str_contains($template, "\0")) {
            throw new InvalidArgumentException('SQL contains a zero byte.');
        }

        /** @var list<scalar|null> $params */
        $params = [];
        $used = [];
        $fragments = [];
        $sql = preg_replace_callback(
            self::MARKERS,
            static function (array $match) use ($arguments, $positional, &$params, &$used, &$fragments): string {
                $marker = $match[0];
                if ($positional && '?' === $marker) {
                    $key = count($params);
                } elseif (!$positional && isset($match['name'])) {
                    $key = $match['name'];
                } else {
                    throw new InvalidArgumentException("Unexpected SQL marker or unclosed delimiter: {$marker}");
                }

                if (!array_key_exists($key, $arguments)) {
                    throw new InvalidArgumentException("Missing SQL argument: {$key}");
                }
                $used[$key] = true;
                $value = $arguments[$key];
                if ($value instanceof FragmentBuilder) {
                    $fragments[$key] ??= $value->build();
                    $part = $fragments[$key];
                    array_push($params, ...$part->params);
                    return $part->parameterized();
                }

                $params[] = $value;
                return '?';
            },
            $template,
        );
        if (null === $sql) {
            throw new InvalidArgumentException(preg_last_error_msg());
        }
        foreach ($arguments as $key => $_) {
            if (!isset($used[$key])) {
                throw new InvalidArgumentException("Unused SQL argument: {$key}");
            }
        }
        return new Fragment($sql, $params);
    }
}
