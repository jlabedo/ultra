<?php

declare(strict_types=1);

namespace Ultra\Schema\Codec;

use Ultra\Schema\ColumnCodec;
use Ultra\Time\Instant;
use Ultra\Time\PlainDateTime;

final class TemporalCodec extends ColumnCodec
{
    public const string DATE = 'Y-m-d';
    public const string LOCAL_TIMESTAMP = 'Y-m-d H:i:s.u';
    public const string OFFSET_TIMESTAMP = 'Y-m-d H:i:s.uP';

    public function __construct(
        public readonly string $format = self::OFFSET_TIMESTAMP,
        public readonly int $precision = 6,
    ) {
        if ($precision < 0 || $precision > 6) {
            throw new \InvalidArgumentException('Timestamp precision must be between zero and six.');
        }
    }

    public static function representation(): string
    {
        return 'string';
    }

    public function normalize(mixed $value): string
    {
        if (self::LOCAL_TIMESTAMP === $this->format) {
            if ($value instanceof PlainDateTime) {
                return $this->truncate("{$value->date} {$value->time}");
            }
            if ($value instanceof Instant) {
                return $this->truncate($value->format(self::LOCAL_TIMESTAMP));
            }
        }
        if (self::OFFSET_TIMESTAMP === $this->format && $value instanceof Instant) {
            return 6 === $this->precision ? (string) $value : $this->truncate($value->format('Y-m-d\TH:i:s.u')) . 'Z';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format($this->format);
        }

        if (is_string($value)) {
            return $value;
        }

        throw new \InvalidArgumentException(match ($this->format) {
            self::LOCAL_TIMESTAMP => 'Expected a date string, DateTimeInterface, Instant or PlainDateTime.',
            self::OFFSET_TIMESTAMP => 'Expected a date string, DateTimeInterface or Instant.',
            default => 'Expected a date string or DateTimeInterface.',
        });
    }

    public function equivalent(mixed $left, mixed $right): bool
    {
        return (
            $left === $right
            || self::DATE !== $this->format
            && is_string($left)
            && is_string($right)
            && null !== ($canonical = $this->comparisonString($left))
            && $canonical === $this->comparisonString($right)
        );
    }

    private function truncate(string $timestamp): string
    {
        $point = strpos($timestamp, '.');
        if (false === $point || 6 === $this->precision) {
            return $timestamp;
        }

        return substr($timestamp, 0, 0 === $this->precision ? $point : $point + 1 + $this->precision);
    }

    private function comparisonString(string $value): ?string
    {
        // Recognize ISO timestamps, including the offset spellings PostgreSQL returns in ISO DateStyle.
        $parts = [];
        $pattern = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-](?:0\d|1[0-5])(?::?[0-5]\d)?(?::[0-5]\d)?)?$/D';
        if (1 !== preg_match($pattern, $value, $parts)) {
            return null;
        }

        $local = $parts[1] . ' ' . $parts[2] . '.' . str_pad($parts[3] ?? '', 6, '0');
        if (self::LOCAL_TIMESTAMP === $this->format) {
            return $local;
        }
        if (!isset($parts[4])) {
            return null;
        }

        $instant = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.uP', $local . $parts[4]);

        return false !== $instant && false === \DateTimeImmutable::getLastErrors() ? $instant->format('U.u') : null;
    }
}
