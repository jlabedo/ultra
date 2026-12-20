<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine\Internal;

use Doctrine\DBAL\Driver\AbstractException;
use Ultra\Postgres\PostgresException;

/** @internal Pass SQLSTATE through DBAL's PostgreSQL exception converter. */
final class Exception extends AbstractException
{
    public function __construct(PostgresException $error)
    {
        parent::__construct($error->getMessage(), $error->sqlState, previous: $error);
    }
}
