<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use RuntimeException;
use Throwable;

/** Use SQLSTATE to classify database failures across adapters. */
final class DatabaseException extends RuntimeException
{
    /** @param list<mixed> $params */
    public function __construct(
        public readonly ?string $sqlState,
        public readonly ?string $sql,
        public readonly array $params,
        Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), previous: $previous);
    }
}
