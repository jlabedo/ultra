<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Ultra\Postgres\PostgresException;

use function count;
use function substr;
use function unpack;

/** @internal Shared across executions of a prepared statement. */
final class Columns
{
    /** @var list<string> */
    public private(set) array $names = [];

    /** @var list<int> */
    public private(set) array $types = [];

    /** @var list<array<string, int|string>> */
    public private(set) array $metadata = [];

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
            $this->metadata[] = [
                'name' => $name,
                'pgsql:oid' => $field['type'],
                'pgsql:table_oid' => $field['table'],
                'pgsql:column' => $field['column'],
                'len' => 65_535 === $field['size'] ? -1 : $field['size'],
            ];
            $offset = $end + 19;
        }
    }

    /** @return list<null|bool|int|float|string> */
    public function decode(string $row): array
    {
        $offset = 2;
        $values = [];
        foreach ($this->types as $oid) {
            $length = unpack('N', $row, $offset)[1];
            $offset += 4;
            if (0xffff_ffff === $length) {
                $values[] = null;
                continue;
            }

            $text = substr($row, $offset, $length);
            $offset += $length;
            $values[] = self::value($oid, $text);
        }

        return $values;
    }

    /** Read a single field without materializing the other columns. */
    public function decodeColumn(string $row, int $column): bool|int|float|string|null
    {
        if (!isset($this->types[$column])) {
            return null;
        }
        // A sole field occupies the rest of the DataRow. Its length is -1 for NULL.
        if (1 === count($this->types)) {
            return "\xff" === $row[2] ? null : self::value($this->types[0], substr($row, 6));
        }

        $offset = 2;
        for ($i = 0; $i < $column; ++$i) {
            $length = unpack('N', $row, $offset)[1];
            $offset += 4 + (0xffff_ffff === $length ? 0 : $length);
        }
        $length = unpack('N', $row, $offset)[1];

        return 0xffff_ffff === $length ? null : self::value($this->types[$column], substr($row, $offset + 4, $length));
    }

    /**
     * @param list<string> $rows
     * @return list<null|bool|int|float|string>
     */
    public function decodeColumnValues(array $rows, int $position, int $column): array
    {
        $values = [];
        if (0 === $column && 1 === count($this->types)) {
            $oid = $this->types[0];
            for (; isset($rows[$position]); ++$position) {
                $row = $rows[$position];
                $values[] = "\xff" === $row[2] ? null : self::value($oid, substr($row, 6));
            }

            return $values;
        }

        for (; isset($rows[$position]); ++$position) {
            $values[] = $this->decodeColumn($rows[$position], $column);
        }

        return $values;
    }

    private static function value(int $oid, string $text): bool|int|float|string
    {
        return match ($oid) {
            16 => 't' === $text,
            20, 21, 23, 26 => (int) $text,
            700, 701 => match ($text) {
                'Infinity' => INF,
                '-Infinity' => -INF,
                'NaN' => NAN,
                default => floatval($text),
            },
            17 => str_starts_with($text, '\\x') ? hex2bin(substr($text, 2)) : stripcslashes($text),
            default => $text,
        };
    }
}
