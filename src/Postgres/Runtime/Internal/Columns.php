<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Binary\Format;
use Ultra\Postgres\PostgresException;

use function array_combine;
use function array_key_first;
use function count;
use function floatval;
use function hex2bin;
use function str_starts_with;
use function stripcslashes;
use function strlen;
use function strpos;
use function substr;
use function unpack;

/** @internal Shared across executions of a prepared statement. */
final class Columns
{
    private const int TEXT = 0;
    private const int INTEGER = 1;
    private const int BOOLEAN = 2;
    private const int FLOAT = 3;
    private const int BYTEA = 4;

    /** @var list<string> */
    public private(set) array $names = [];

    /** @var list<int> */
    public private(set) array $types = [];

    /** @var list<array<string, int|string>> */
    public private(set) array $metadata = [];

    /** @var list<int> */
    private array $decoders = [];

    /** @var array<array-key, int>|null */
    private ?array $namedDecoders = [];

    private bool $native = false;
    private ?Format $numericFormat = null;
    private ?Format $associativeFormat = null;

    public function __construct(string $description = '')
    {
        if ('' === $description) {
            return;
        }

        $count = unpack('n', $description)[1];
        $offset = 2;
        for ($i = 0; $i < $count; ++$i) {
            $end = strpos($description, "\0", $offset);
            if (false === $end || ($end + 19) > strlen($description)) {
                throw new PostgresException('Invalid PostgreSQL RowDescription.');
            }

            $name = substr($description, $offset, $end - $offset);
            $field = unpack('Ntable/ncolumn/Ntype/nsize/Nmodifier/nformat', $description, $end + 1);
            $this->names[] = $name;
            $this->types[] = $field['type'];
            $this->decoders[] = match ($field['type']) {
                16 => self::BOOLEAN,
                20, 21, 23, 26 => self::INTEGER,
                700, 701 => self::FLOAT,
                17 => self::BYTEA,
                default => self::TEXT,
            };
            $this->metadata[] = [
                'name' => $name,
                'pgsql:oid' => $field['type'],
                'pgsql:table_oid' => $field['table'],
                'pgsql:column' => $field['column'],
                'len' => 65_535 === $field['size'] ? -1 : $field['size'],
            ];
            $offset = $end + 19;
        }

        // Build the associative layout once per description, keeping the wire order.
        $named = array_combine($this->names, $this->decoders);
        $this->namedDecoders = count($named) === $count ? $named : null;

        // A single field needs no length scan. Both bytea representations need PHP decoding.
        $this->native = $count > 1 && extension_loaded('binary') && !in_array(self::BYTEA, $this->decoders, true);
    }

    /** @param array<array-key, int> $decoders */
    private static function compile(array $decoders): Format
    {
        // Only the keys and column order vary between result descriptions.
        static $count = Format::uint16BE();
        static $length = Format::int32BE();
        static $types = [
            self::TEXT => Format::lengthPrefixed(Format::bytes(), $length, nullLength: -1),
            self::INTEGER => Format::lengthPrefixed(Format::decimalInteger(), $length, nullLength: -1),
            self::BOOLEAN => Format::lengthPrefixed(
                Format::variant(Format::uint8(), [0x74 => true, 0x66 => false]),
                $length,
                nullLength: -1,
            ),
            self::FLOAT => Format::lengthPrefixed(Format::decimalFloat(), $length, nullLength: -1),
        ];
        $fields = [];
        foreach ($decoders as $key => $decoder) {
            $fields[$key] = $types[$decoder];
        }

        return Format::record($fields, countPrefix: $count);
    }

    /**
     * Duplicate names require positional decoding so every field is consumed.
     * @return Format<array<array-key, null|bool|int|float|string>>|null
     */
    public function format(bool $associative): ?Format
    {
        if (!$this->native || $associative && null === $this->namedDecoders) {
            return null;
        }
        if ($associative) {
            return $this->associativeFormat ??= self::compile($this->namedDecoders);
        }

        return $this->numericFormat ??= self::compile($this->decoders);
    }

    /** @return ($associative is true ? array<array-key, null|bool|int|float|string> : list<null|bool|int|float|string>) */
    public function decode(string $row, bool $associative = false): array
    {
        $decoders = $associative ? $this->namedDecoders : $this->decoders;
        if (null === $decoders) {
            // Duplicate aliases still consume a field each. The last occurrence wins.
            return array_combine($this->names, $this->decode($row));
        }

        if (1 === count($decoders)) {
            return [array_key_first($decoders) => $this->decodeColumn($row, 0)];
        }

        if ($this->native && null !== ($format = $this->format($associative))) {
            return $format->unpack($row);
        }

        $offset = 2;
        $values = [];
        foreach ($decoders as $key => $decoder) {
            $length = unpack('N', $row, $offset)[1];
            $offset += 4;
            if (0xffff_ffff === $length) {
                $values[$key] = null;
                continue;
            }

            $text = substr($row, $offset, $length);
            $offset += $length;
            $values[$key] = match ($decoder) {
                self::TEXT => $text,
                self::INTEGER => (int) $text,
                self::BOOLEAN => 't' === $text,
                default => self::value($decoder, $text),
            };
        }

        return $values;
    }

    /** Read a single field without materializing the other columns. */
    public function decodeColumn(string $row, int $column): bool|int|float|string|null
    {
        if (!isset($this->decoders[$column])) {
            return null;
        }
        // A sole field occupies the rest of the DataRow. Its length is -1 for NULL.
        if (1 === count($this->decoders)) {
            return "\xff" === $row[2] ? null : self::value($this->decoders[0], substr($row, 6));
        }

        $offset = 2;
        for ($i = 0; $i < $column; ++$i) {
            $length = unpack('N', $row, $offset)[1];
            $offset += 4 + (0xffff_ffff === $length ? 0 : $length);
        }
        $length = unpack('N', $row, $offset)[1];

        return 0xffff_ffff === $length
            ? null
            : self::value($this->decoders[$column], substr($row, $offset + 4, $length));
    }

    /**
     * @param list<string> $rows
     * @return list<null|bool|int|float|string>
     */
    public function decodeColumnValues(array $rows, int $position, int $column): array
    {
        $values = [];
        if (0 === $column && 1 === count($this->decoders)) {
            $decoder = $this->decoders[0];
            // The field starts at byte six. Only a NULL length (-1) starts with 0xff.
            if (self::INTEGER === $decoder) {
                for (; isset($rows[$position]); ++$position) {
                    $row = $rows[$position];
                    $values[] = "\xff" === $row[2] ? null : (int) substr($row, 6);
                }
            } elseif (self::TEXT === $decoder) {
                for (; isset($rows[$position]); ++$position) {
                    $row = $rows[$position];
                    $values[] = "\xff" === $row[2] ? null : substr($row, 6);
                }
            } else {
                for (; isset($rows[$position]); ++$position) {
                    $row = $rows[$position];
                    $values[] = "\xff" === $row[2] ? null : self::value($decoder, substr($row, 6));
                }
            }

            return $values;
        }

        for (; isset($rows[$position]); ++$position) {
            $values[] = $this->decodeColumn($rows[$position], $column);
        }

        return $values;
    }

    private static function value(int $decoder, string $text): bool|int|float|string
    {
        return match ($decoder) {
            self::BOOLEAN => 't' === $text,
            self::INTEGER => (int) $text,
            self::FLOAT => match ($text) {
                'Infinity' => INF,
                '-Infinity' => -INF,
                'NaN' => NAN,
                default => floatval($text),
            },
            self::BYTEA => str_starts_with($text, '\\x') ? hex2bin(substr($text, 2)) : stripcslashes($text),
            default => $text,
        };
    }
}
