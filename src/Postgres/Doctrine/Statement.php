<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\ParameterType;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Statement as Prepared;

/** @internal */
final readonly class Statement implements DriverStatement
{
    public function __construct(
        private Prepared $prepared,
    ) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type = ParameterType::STRING): void
    {
        $this->prepared->bindValue($param, $value, match ($type) {
            ParameterType::NULL => Prepared::PARAM_NULL,
            ParameterType::INTEGER => Prepared::PARAM_INT,
            ParameterType::BOOLEAN => Prepared::PARAM_BOOL,
            ParameterType::BINARY, ParameterType::LARGE_OBJECT => Prepared::PARAM_LOB,
            ParameterType::STRING, ParameterType::ASCII => Prepared::PARAM_STR,
        });
    }

    public function execute(): Result
    {
        try {
            return new Result($this->prepared->executeQuery());
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }
}
