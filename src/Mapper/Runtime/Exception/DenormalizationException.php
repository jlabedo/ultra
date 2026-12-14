<?php

declare(strict_types=1);

namespace Ultra\Mapper\Exception;

use Ultra\Mapper\Path;

class DenormalizationException extends \RuntimeException
{
    /** @param list<self> $errors */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?Path $path = null,
        private readonly array $errors = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** @return non-empty-list<self> */
    public function errors(): array
    {
        return [] === $this->errors ? [$this] : $this->errors;
    }

    /** @param non-empty-list<self> $errors */
    public static function fromErrors(array $errors): self
    {
        return 1 === count($errors) ? $errors[0] : new self('Multiple denormalization errors.', errors: $errors);
    }

    public static function atPath(string $message, Path $path): self
    {
        return new self("{$message} at path {$path}", path: $path);
    }
}
