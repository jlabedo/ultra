<?php

declare(strict_types=1);

namespace Ultra\Mapper\Attribute;

/** Configures the format of a date property during normalization. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class DateFormat
{
    public function __construct(
        public ?string $format = null,
        public ?string $contextKey = null,
    ) {
        if (null === $format && null === $contextKey) {
            throw new \InvalidArgumentException('DateFormat requires a format or a context key.');
        }
        if ('' === $format || null !== $format && str_contains($format, "\0")) {
            throw new \InvalidArgumentException('DateFormat requires a non-empty format without null bytes.');
        }
    }
}
