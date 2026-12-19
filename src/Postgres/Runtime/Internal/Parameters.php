<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use InvalidArgumentException;
use Ultra\Postgres\Statement;

use function array_is_list;
use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function pack;
use function str_contains;
use function strlen;

/** @internal Compile PDO markers once. Bind always sends values separately from SQL text. */
final readonly class Parameters
{
    private string $anonymousParse;
    private string $anonymousBind;

    /** @param array<string, int> $names */
    private function __construct(
        public string $sql,
        private array $names,
        public int $count,
    ) {}

    /** COPY FROM switches the server to a different protocol before it reads the next Bind. */
    public static function rejectCopy(string $sql): void
    {
        if (false === stripos($sql, 'copy')) {
            return;
        }

        $comments = '/\A(?:[\s;]++|--[^\r\n]*+|(?<block>\/\*(?:[^*\/]++|\/(?!\*)|\*(?!\/)|(?&block))*\*\/))*COPY\b/i';
        if (0 !== preg_match($comments, $sql)) {
            throw new InvalidArgumentException('Use copyFrom() or copyTo() outside a pipeline.');
        }
    }

    public static function parse(string $sql): self
    {
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('SQL contains a zero byte.');
        }

        self::rejectCopy($sql);
        $names = [];
        $count = 0;
        $native = 0;
        $m = [];
        $output = '';
        $start = 0;
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            // Skip ordinary SQL in C. Only these characters can start a marker or a quoted/commented region.
            $i += strcspn($sql, "-/'\":?$", $i);
            if ($i === $length) {
                break;
            }
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ('-' === $char && '-' === $next) {
                $i += strcspn($sql, "\r\n", $i);
            } elseif ('/' === $char && '*' === $next) {
                $depth = 1;
                for ($i += 2; $depth > 0 && $i < $length; ++$i) {
                    if ('/' === $sql[$i] && '*' === ($sql[$i + 1] ?? '')) {
                        ++$depth;
                        ++$i;
                    } elseif ('*' === $sql[$i] && '/' === ($sql[$i + 1] ?? '')) {
                        --$depth;
                        ++$i;
                    }
                }
                --$i;
            } elseif ("'" === $char || '"' === $char) {
                $escape = "'" === $char && $i > 0 && in_array($sql[$i - 1], ['e', 'E'], true);
                while (++$i < $length) {
                    if ($escape && '\\' === $sql[$i]) {
                        ++$i;
                    } elseif ($sql[$i] === $char) {
                        if (($sql[$i + 1] ?? '') !== $char) {
                            break;
                        }
                        ++$i;
                    }
                }
            } elseif ('$' === $char && preg_match('/\G\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$/', $sql, $m, 0, $i)) {
                $end = strpos($sql, $m[0], $i + strlen($m[0]));
                $i = false === $end ? $length : $end + strlen($m[0]) - 1;
            } elseif ('$' === $char && preg_match('/\G\$(\d+)/', $sql, $m, 0, $i)) {
                $native = max($native, (int) $m[1]);
                $i += strlen($m[0]) - 1;
            } elseif (':' === $char && ':' === $next) {
                ++$i;
            } elseif (':' === $char && preg_match('/\G:([a-zA-Z_][a-zA-Z_0-9]*)/', $sql, $m, 0, $i)) {
                $names[$m[1]] ??= ++$count;
                $output .= substr($sql, $start, $i - $start) . '$' . $names[$m[1]];
                $i += strlen($m[0]) - 1;
                $start = $i + 1;
            } elseif ('?' === $char) {
                $output .= substr($sql, $start, $i - $start);
                if ('?' === $next) {
                    $output .= '?';
                    ++$i;
                } else {
                    $output .= '$' . ++$count;
                }
                $start = $i + 1;
            }
        }

        if (0 !== $native && 0 !== $count || [] !== $names && count($names) !== $count) {
            throw new InvalidArgumentException('Cannot mix positional, named and native parameters.');
        }
        if (max($count, $native) > 65_535) {
            throw new InvalidArgumentException('PostgreSQL accepts at most 65535 parameters.');
        }

        return new self($output . substr($sql, $start), $names, max($count, $native));
    }

    public function index(int|string $key): int
    {
        if (is_int($key) && [] === $this->names && $key > 0 && $key <= $this->count) {
            return $key - 1;
        }
        if (is_string($key) && isset($this->names[ltrim($key, ':')])) {
            return $this->names[ltrim($key, ':')] - 1;
        }

        throw new InvalidArgumentException("Unknown PostgreSQL parameter {$key}.");
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<int, int|null>|null $types
     */
    public function anonymous(array $values, ?array $types = null, bool $pipeline = false): string
    {
        $this->anonymousParse ??= Wire::frame('P', "\0" . $this->sql . "\0\0\0");
        $this->anonymousBind ??= $this->bindHeader('');

        return $this->bind(
            $this->anonymousBind,
            $values,
            $types,
            $this->anonymousParse,
            $pipeline ? Session::DESCRIBE . Session::EXECUTE : Session::DESCRIBE . Session::EXECUTE . Session::SYNC,
        );
    }

    /** Unnamed portal, statement name, text format for all values, parameter count. */
    public function bindHeader(string $name): string
    {
        return "\0" . $name . "\0\0\0" . pack('n', $this->count);
    }

    /**
     * Assemble adjacent messages with Bind to avoid copying a completed frame into a second string.
     * Prepared statements need the Bind frame alone so they can reuse it across a pipeline boundary.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, int|null>|null $types Bound values and their types are already indexed by position.
     */
    public function bind(
        string $payload,
        array $values,
        ?array $types = null,
        string $parse = '',
        string $execute = '',
    ): string {
        if (count($values) !== $this->count) {
            throw new InvalidArgumentException("Expected {$this->count} parameters.");
        }
        if (null === $types && [] !== $this->names) {
            $ordered = [];
            foreach ($values as $key => $value) {
                $ordered[$this->index($key)] = $value;
            }
            $values = $ordered;
        }
        if (!array_is_list($values)) {
            ksort($values);
            if (!array_is_list($values)) {
                throw new InvalidArgumentException('Missing or duplicate PostgreSQL parameter.');
            }
        }

        // A single text or integer value needs no intermediate payload. Both length words
        // and the two-byte result format count belong to Bind, unlike the adjacent messages.
        if (1 === $this->count && null === $types && (is_string($values[0]) || is_int($values[0]))) {
            $text = (string) $values[0];
            if (str_contains($text, "\0")) {
                throw new InvalidArgumentException('Use PARAM_LOB for binary data.');
            }
            $length = strlen($text);
            return (
                $parse
                . 'B'
                . pack('N', strlen($payload) + 10 + $length)
                . $payload
                . pack('N', $length)
                . $text
                . "\0\0"
                . $execute
            );
        }

        foreach ($values as $index => $value) {
            $type = $types[$index] ?? null;
            if (null === $value || Statement::PARAM_NULL === $type) {
                $payload .= "\xff\xff\xff\xff";
                continue;
            }

            $text = match ($type) {
                Statement::PARAM_INT => (string) (int) $value,
                Statement::PARAM_STR => (string) $value,
                Statement::PARAM_LOB => self::binary($value),
                Statement::PARAM_BOOL => $value ? 't' : 'f',
                null => match (true) {
                    is_bool($value) => $value ? 't' : 'f',
                    is_string($value), is_int($value) => (string) $value,
                    is_float($value) => match (true) {
                        is_nan($value) => 'NaN',
                        is_infinite($value) => $value > 0 ? 'Infinity' : '-Infinity',
                        default => json_encode($value, JSON_THROW_ON_ERROR),
                    },
                    is_resource($value) => self::binary($value),
                    default => throw new InvalidArgumentException('Expected a scalar, stream or null.'),
                },
                default => throw new InvalidArgumentException('Unsupported parameter type.'),
            };
            if (str_contains($text, "\0")) {
                throw new InvalidArgumentException('Use PARAM_LOB for binary data.');
            }
            $payload .= pack('N', strlen($text));
            $payload .= $text;
        }

        // Length includes its own four bytes and the two-byte result format count.
        return $parse . 'B' . pack('N', strlen($payload) + 6) . $payload . "\0\0" . $execute;
    }

    public static function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Expected bytes or a readable stream.');
        }

        return '\\x' . bin2hex($value);
    }
}
