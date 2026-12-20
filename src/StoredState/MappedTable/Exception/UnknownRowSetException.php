<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Exception;

use Psr\Container\NotFoundExceptionInterface;

final class UnknownRowSetException extends \InvalidArgumentException implements NotFoundExceptionInterface
{
    public function __construct(string $id)
    {
        parent::__construct(sprintf('Unknown mapped row set "%s".', $id));
    }
}
