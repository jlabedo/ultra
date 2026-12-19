<?php

declare(strict_types=1);

namespace Ultra\Sql\Internal;

use InvalidArgumentException;

/** @internal Copy scalar values so references in caller arrays cannot change a fragment. */
final class Bindings
{
    /**
     * @param array<array-key, mixed> $values
     * @return non-empty-list<scalar|null>
     */
    public static function copy(array $values): array
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('Expected an ordered SQL value list.');
        }
        $params = [];
        foreach ($values as $value) {
            if (null !== $value && !is_scalar($value)) {
                throw new InvalidArgumentException('SQL values must be scalar or null.');
            }
            $params[] = $value;
        }
        if ([] === $params) {
            throw new InvalidArgumentException('Expected at least one SQL value.');
        }
        return $params;
    }
}
