<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use RuntimeException;

final class PostgresException extends RuntimeException
{
    /** @param array<string, string> $fields PostgreSQL ErrorResponse fields, keyed by protocol identifier. */
    public function __construct(
        string $message,
        public readonly string $sqlState = '08006',
        public readonly array $fields = [],
        public readonly ?int $pipelineIndex = null,
    ) {
        parent::__construct($message);
    }

    /** @internal */
    public static function server(string $payload, ?int $index = null): self
    {
        $fields = [];
        foreach (explode("\0", $payload) as $field) {
            if ('' === $field) {
                continue;
            }
            $fields[$field[0]] = substr($field, 1);
        }

        return new self($fields['M'] ?? 'PostgreSQL error', $fields['C'] ?? 'XX000', $fields, $index);
    }
}
