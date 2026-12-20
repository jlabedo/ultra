<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use RuntimeException;
use Throwable;

class PostgresException extends RuntimeException
{
    public private(set) ?string $sql = null;
    /** @var list<mixed> */
    public private(set) array $params = [];
    public readonly ?string $constraintName;

    /**
     * @param array<string, string> $fields PostgreSQL ErrorResponse fields, keyed by protocol identifier.
     * @param list<int> $completedRowCounts Row counts acknowledged before a pipeline error, even if rolled back.
     */
    public function __construct(
        string $message,
        public readonly ?string $sqlState = '08006',
        public readonly array $fields = [],
        public readonly ?int $pipelineIndex = null,
        public readonly array $completedRowCounts = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
        $this->constraintName = $fields['n'] ?? null;
    }

    /**
     * @internal
     * @param list<mixed> $params
     */
    public function withQuery(?string $sql, array $params): static
    {
        // A later submission can trigger synchronization of an earlier command.
        if (null !== $this->sql) {
            return $this;
        }
        $this->sql = $sql;
        $this->params = $params;

        return $this;
    }

    /**
     * @internal
     * @param array<string, string> $fields
     * @param list<int> $completedRowCounts
     */
    public static function fromSqlState(
        string $message,
        ?string $sqlState,
        array $fields = [],
        ?int $index = null,
        array $completedRowCounts = [],
        ?Throwable $previous = null,
    ): self {
        $args = [$message, $sqlState, $fields, $index, $completedRowCounts, $previous];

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

    /**
     * @internal
     * @param list<int> $completedRowCounts
     */
    public static function server(string $payload, ?int $index = null, array $completedRowCounts = []): self
    {
        $fields = [];
        foreach (explode("\0", $payload) as $field) {
            if ('' === $field) {
                continue;
            }
            $fields[$field[0]] = substr($field, 1);
        }

        return self::fromSqlState(
            $fields['M'] ?? 'PostgreSQL error',
            $fields['C'] ?? 'XX000',
            $fields,
            $index,
            $completedRowCounts,
        );
    }
}
