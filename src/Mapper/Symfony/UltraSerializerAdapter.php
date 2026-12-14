<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\UltraNormalizer;

final readonly class UltraSerializerAdapter implements NormalizerInterface, DenormalizerInterface
{
    /** @param array<class-string, true> $supportedTypes */
    public function __construct(
        private UltraNormalizer $mapper,
        private array $supportedTypes,
    ) {}

    public function getSupportedTypes(?string $format): array
    {
        return $this->supportedTypes;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return is_object($data) && isset($this->supportedTypes[$data::class]);
    }

    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return isset($this->supportedTypes[$type]);
    }

    public function normalize(
        mixed $data,
        ?string $format = null,
        array $context = [],
    ): array|string|int|float|bool|null {
        if (!is_object($data)) {
            throw new NotNormalizableValueException('Expected an object.');
        }
        self::checkContext($context);

        return $this->mapper->toScalar($data, $context);
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): ?object
    {
        self::checkContext($context);
        if (!isset($this->supportedTypes[$type])) {
            throw new NotNormalizableValueException("Unsupported Mapper type {$type}.");
        }

        try {
            if (null !== $data && !is_scalar($data) && !is_array($data)) {
                throw new DenormalizationException('Expected scalar or array input.');
            }
            // HttpKernel uses the CSV format for query strings and string-only form data.
            $collect = is_array($context['not_normalizable_value_exceptions'] ?? null);
            /** @var class-string $type */
            return $this->mapper->fromScalar(
                $data,
                $type,
                $collect || 'csv' === $format
                    ? new DenormalizationContext(coerceStrings: 'csv' === $format, collectErrors: $collect)
                    : null,
            );
        } catch (DenormalizationException $exception) {
            $prefix = $context['deserialization_path'] ?? '';
            $prefix = is_string($prefix) ? $prefix : '';
            foreach ($exception->errors() as $failure) {
                $path = $failure->path?->toPropertyPath($prefix) ?? $prefix;
                $error = new NotNormalizableValueException(
                    '' === $path ? 'Invalid value.' : "Invalid value at {$path}.",
                    previous: $failure,
                    path: $path,
                );
                if (!is_array($context['not_normalizable_value_exceptions'] ?? null)) {
                    throw $error;
                }
                $context['not_normalizable_value_exceptions'][] = $error;
            }

            return null;
        }
    }

    /** @param array<array-key, mixed> $context */
    private static function checkContext(array $context): void
    {
        if (isset($context['groups'])) {
            throw new \LogicException('Ultra Mapper does not support Symfony serialization groups.');
        }
    }
}
