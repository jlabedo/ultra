<?php

declare(strict_types=1);

namespace Ultra\Mapper\Exception;

final class UnsupportedMappingDirectionException extends \RuntimeException
{
    public static function forType(string $type, string $operation, ?string $path = null): self
    {
        return new self(sprintf(
            'Mapping type "%s" does not support %s%s.',
            $type,
            $operation,
            null === $path ? '' : sprintf(' at "%s"', $path),
        ));
    }
}
