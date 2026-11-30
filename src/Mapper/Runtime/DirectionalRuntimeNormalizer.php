<?php

declare(strict_types=1);

namespace Ultra\Mapper;

use Ultra\Mapper\Exception\UnsupportedMappingDirectionException;

/** @internal */
final readonly class DirectionalRuntimeNormalizer implements NormalizerInterface
{
    /** @param class-string $mappedType */
    public function __construct(
        private RuntimeNormalizerInterface $inner,
        private string $mappedType,
        private MappingDirection $direction,
    ) {}

    public function toScalar(mixed $value, UltraNormalizer $normalizer): array|bool|float|int|string|null
    {
        if (!$this->direction->allowsNormalization()) {
            throw UnsupportedMappingDirectionException::forType($this->mappedType, 'normalization');
        }

        return $this->inner->toScalar($value, $normalizer);
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        if (!$this->direction->allowsDenormalization()) {
            throw UnsupportedMappingDirectionException::forType($this->mappedType, 'denormalization');
        }

        return $this->inner->fromScalar($value, $type, $normalizer, $context);
    }
}
