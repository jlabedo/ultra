<?php

declare(strict_types=1);

namespace Ultra\Schema\Codec;

use Ultra\Schema\ColumnCodec;

final class DateCodec extends ColumnCodec
{
    public static function representation(): string
    {
        return 'string';
    }

    public static function supportsKeys(): bool
    {
        return true;
    }

    public function normalize(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_string($value)
            ? $value
            : throw new \InvalidArgumentException('Expected a date string or DateTimeInterface.');
    }

    public function key(mixed $value): string
    {
        $date = $this->normalize($value);
        $parts = [];
        if (
            1 !== preg_match('/\A([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})\z/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            throw new \InvalidArgumentException('Use a valid date key in YYYY-MM-DD format.');
        }

        return sprintf('%s-%02d-%02d', $parts[1], (int) $parts[2], (int) $parts[3]);
    }
}
