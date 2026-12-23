<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal Shared storage representation for instance keys and composite scopes. */
final class IdentifierParts
{
    /** @param array<array-key, mixed> $parts */
    public static function encode(array $parts): string
    {
        if (!array_is_list($parts) || !array_all($parts, static fn(mixed $id): bool => is_string($id))) {
            throw new \InvalidArgumentException('A cache identifier must be an ordered list of strings.');
        }
        /** @var list<string> $parts */
        return self::encodeSelected($parts);
    }

    /**
     * RefreshOn captures each selected part as a string at emission.
     * @param string|list<string> $parts
     */
    public static function encodeSelected(string|array $parts): string
    {
        return is_string($parts) ? $parts : json_encode($parts, JSON_THROW_ON_ERROR);
    }

    /** @param string|list<string> $scope */
    public static function scope(string|array $scope): string
    {
        if (is_string($scope)) {
            return $scope;
        }
        if ([] === $scope) {
            throw new \InvalidArgumentException('A composite scope must have at least one part.');
        }
        return self::encode($scope);
    }

    /** @return list<string> */
    public static function decode(string $value): array
    {
        $parts = json_decode($value, false, flags: JSON_THROW_ON_ERROR);
        if (
            !is_array($parts)
            || !array_is_list($parts)
            || !array_all($parts, static fn(mixed $id): bool => is_string($id))
        ) {
            throw new \UnexpectedValueException('Expected an ordered list of strings.');
        }
        /** @var list<string> $parts */
        return $parts;
    }
}
