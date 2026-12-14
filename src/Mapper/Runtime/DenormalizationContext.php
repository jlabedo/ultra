<?php

declare(strict_types=1);

namespace Ultra\Mapper;

use Ultra\Mapper\Exception\DenormalizationException;

class DenormalizationContext
{
    public readonly Path $path;

    public function __construct(
        ?Path $path = null,
        public readonly bool $coerceStrings = false,
        public readonly bool $collectErrors = false,
    ) {
        $this->path = $path ?? Path::new();
    }

    public function with(?Path $path = null): self
    {
        return new self(
            path: $path ?? $this->path,
            coerceStrings: $this->coerceStrings,
            collectErrors: $this->collectErrors,
        );
    }

    /** @param list<DenormalizationException> $errors */
    public function collect(array &$errors, DenormalizationException $error): void
    {
        if (!$this->collectErrors) {
            throw $error;
        }

        array_push($errors, ...$error->errors());
    }

    public function resolveTypeMismatch(mixed $value, string $expected, Path $path): int|float|bool
    {
        if ($this->coerceStrings && is_string($value)) {
            $converted = match ($expected) {
                'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
                'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                default => null,
            };
            if (is_int($converted) || is_bool($converted) || is_float($converted) && is_finite($converted)) {
                return $converted;
            }
        }

        throw new DenormalizationException(
            "Type mismatch at path {$path}: expected {$expected}, got " . gettype($value),
            path: $path,
        );
    }
}
