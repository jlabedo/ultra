<?php

declare(strict_types=1);

namespace Ultra\Mapper\Exception;

use Ultra\Mapper\Path;

class DenormalizationException extends \RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?Path $path = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function atPath(string $message, Path $path): self
    {
        return new self("{$message} at path {$path}", path: $path);
    }
}
