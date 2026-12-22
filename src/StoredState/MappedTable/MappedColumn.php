<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\JsonbCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\ColumnCodec;
use Ultra\Schema\JsonNull;

/** @internal Column metadata and value semantics for a compiled row set. */
final readonly class MappedColumn
{
    public bool $hasDefault;
    /** True when a normalized assignment has no further column-level checks at flush. */
    public bool $canMerge;
    public ?string $type;
    public ?string $keyType;

    /** @param ColumnCodec|class-string<ColumnCodec> $codec Symfony supplies a class during compilation. */
    public function __construct(
        public bool $nullable,
        public ColumnCodec|string $codec,
        public string $sqlType,
        public bool $hasExplicitCollation = false,
        public ?string $defaultExpression = null,
        public bool $indexed = false,
    ) {
        // PostgreSQL expands serial pseudo-types into an integer with a nextval() default.
        $this->hasDefault =
            null !== $defaultExpression
            || in_array(
                strtolower(trim($sqlType)),
                ['smallserial', 'serial', 'bigserial', 'serial2', 'serial4', 'serial8'],
                true,
            );
        $this->canMerge = match ($sqlType) {
            'integer' => $codec instanceof IntegerCodec && $codec->int32,
            'bigint' => $codec instanceof IntegerCodec && !$codec->int32,
            'boolean' => $codec instanceof BooleanCodec,
            // Even a non-unique B-tree index can reject an oversized intermediate value.
            'text' => !$indexed && $codec instanceof TextCodec,
            'jsonb' => !$indexed && $codec instanceof JsonbCodec,
            default => false,
        };
        $this->type = $codec::representation();
        $this->keyType = $codec::supportsKeys() ? $this->type : null;
        if (null !== $this->keyType && !in_array($this->keyType, ['int', 'string'], true)) {
            throw new \InvalidArgumentException('A codec supporting keys must use an int or string representation.');
        }
    }

    public function normalize(mixed $value): mixed
    {
        if (null !== $value) {
            return $this->checkedValue($this->boundCodec()->normalize($value));
        }
        if (false === $this->nullable) {
            throw new \InvalidArgumentException('This column is not nullable.');
        }

        return null;
    }

    public function key(mixed $value): int|string
    {
        $key = $this->boundCodec()->key($value);
        if (null !== $this->keyType && get_debug_type($key) !== $this->keyType) {
            throw new \InvalidArgumentException('The codec returned a key that does not match its declared type.');
        }

        return $key;
    }

    /** Detach mutable values without changing the representation of scalar reads. */
    public function copy(mixed $value): mixed
    {
        return is_scalar($value) ? $value : $this->normalize($value);
    }

    public function equivalent(mixed $left, mixed $right): bool
    {
        return null === $left || null === $right ? $left === $right : $this->boundCodec()->equivalent($left, $right);
    }

    /** @internal An insert candidate must fit even when a conflict will apply a relative increment. */
    public function fitsInteger(int $value): bool
    {
        return 'bigint' === $this->sqlType || $value >= -2_147_483_648 && $value <= 2_147_483_647;
    }

    public function increment(mixed $value, int $delta): int
    {
        $codec = $this->codec;
        if (!$codec instanceof IntegerCodec) {
            throw new \LogicException('An increment requires the built-in integer codec.');
        }

        return $codec->normalize(IntegerCodec::add($value, $delta));
    }

    public function encode(mixed $value): int|string|float|bool|null
    {
        return null === $value ? null : $this->boundCodec()->encode($value);
    }

    public function decode(mixed $value): mixed
    {
        if (null === $value) {
            return $this->normalize($value);
        }

        $codec = $this->boundCodec();
        $decoded = $this->checkedValue($codec->decode($value));

        return is_scalar($decoded) || $codec->decodesDetachedValues() ? $decoded : $this->normalize($decoded);
    }

    private function checkedValue(int|string|float|bool|array|\stdClass|JsonNull $value): mixed
    {
        if (null !== $this->type && 'JSON' !== $this->type && get_debug_type($value) !== $this->type) {
            throw new \UnexpectedValueException(sprintf(
                'Column codec declares %s but returned %s.',
                $this->type,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    private function boundCodec(): ColumnCodec
    {
        return $this->codec instanceof ColumnCodec
            ? $this->codec
            : throw new \LogicException('A mapped column must be bound to its codec before use.');
    }
}
