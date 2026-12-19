<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use RuntimeException;
use Throwable;

class DatabaseException extends RuntimeException
{
    /** @param list<mixed> $params */
    public function __construct(
        public readonly ?string $sqlState,
        public readonly ?string $sql,
        public readonly array $params,
        Throwable $previous,
        public readonly ?string $constraintName = null,
    ) {
        parent::__construct($previous->getMessage(), previous: $previous);
    }

    /** @param list<mixed> $params */
    public static function fromSqlState(
        ?string $sqlState,
        ?string $sql,
        array $params,
        Throwable $previous,
        ?string $constraintName = null,
    ): self {
        $args = [$sqlState, $sql, $params, $previous, $constraintName];

        return match ($sqlState) {
            '23505' => new UniqueConstraintViolation(...$args),
            '23503' => new ForeignKeyViolation(...$args),
            '23502' => new NotNullViolation(...$args),
            '23514' => new CheckViolation(...$args),
            '23P01' => new ExclusionViolation(...$args),
            '40001' => new SerializationFailure(...$args),
            '40P01' => new DeadlockDetected(...$args),
            '55P03' => new LockNotAvailable(...$args),
            default => new self(...$args),
        };
    }
}
