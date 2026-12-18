<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use SensitiveParameter;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;

final class Driver extends AbstractPostgreSQLDriver
{
    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $options = [];
        foreach ($params as $key => $value) {
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $options[$key] = (string) $value;
        }

        try {
            $persistent = $params['persistent'] ?? $params['driverOptions'][Client::ATTR_PERSISTENT] ?? false;

            return new Connection(new Client($options, options: [Client::ATTR_PERSISTENT => $persistent]));
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }
}
