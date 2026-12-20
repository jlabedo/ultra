<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine\Internal;

use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\ParameterType;
use Ultra\Postgres\Internal\Client;
use Ultra\Postgres\Internal\Parameters;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Statement as Prepared;

/** @internal */
final class Statement implements DriverStatement
{
    /** @var array<int, mixed> */
    private array $values = [];

    /** @var array<int, int> */
    private array $types = [];

    public function __construct(
        private readonly Client $client,
        private readonly Parameters $parameters,
    ) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type = ParameterType::STRING): void
    {
        $index = $this->parameters->index($param);
        $this->values[$index] = $value;
        $this->types[$index] = match ($type) {
            ParameterType::NULL => Prepared::PARAM_NULL,
            ParameterType::INTEGER => Prepared::PARAM_INT,
            ParameterType::BOOLEAN => Prepared::PARAM_BOOL,
            ParameterType::BINARY, ParameterType::LARGE_OBJECT => Prepared::PARAM_LOB,
            ParameterType::STRING, ParameterType::ASCII => Prepared::PARAM_STR,
        };
    }

    public function execute(): Result
    {
        try {
            return new Result($this->client->executeBound($this->parameters, $this->values, $this->types));
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }
}
