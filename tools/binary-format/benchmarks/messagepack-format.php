<?php

declare(strict_types=1);

use Binary\Format as F;

/** @return array<int, int|bool|F|null> */
function scalarCases(): array
{
    return (
        range(0, 127)
        + array_combine(range(224, 255), range(-32, -1))
        + [
            0xc0 => null,
            0xc2 => false,
            0xc3 => true,

            0xca => F::float32BE(),
            0xcb => F::float64BE(),
            0xcc => F::uint8(),
            0xcd => F::uint16BE(),
            0xce => F::uint32BE(),
            0xcf => F::uint64BE(),
            0xd0 => F::int8(),
            0xd1 => F::int16BE(),
            0xd2 => F::int32BE(),
            0xd3 => F::int64BE(),
        ]
    );
}

/** Decode the MessagePack subset representable as PHP scalars and arrays. */
function messagePackFormat(): F
{
    return F::recursive(static function (F $self): F {
        $cases = scalarCases()
        + [
            0x80 => [],
            0x90 => [],
            0xa0 => '',
            0xdc => F::listOf($self, count: F::uint16BE()),
            0xdd => F::listOf($self, count: F::uint32BE()),
            0xde => F::mapOf($self, $self, count: F::uint16BE()),
            0xdf => F::mapOf($self, $self, count: F::uint32BE()),
        ];
        foreach ([F::uint8(), F::uint16BE(), F::uint32BE()] as $i => $length) {
            $cases[0xc4 + $i] = $cases[0xd9 + $i] = F::lengthPrefixed(F::bytes(), $length);
        }
        for ($size = 1; $size <= 15; ++$size) {
            $cases[0x80 + $size] = F::mapOf($self, $self, count: $size);
            $cases[0x90 + $size] = F::listOf($self, count: $size);
        }
        for ($length = 1; $length <= 31; ++$length) {
            $cases[0xa0 + $length] = F::bytes($length);
        }
        return F::variant(F::uint8(), $cases);
    });
}
