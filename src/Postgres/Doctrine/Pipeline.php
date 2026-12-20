<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine;

use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Throwable;
use Ultra\Postgres\Future;
use Ultra\Postgres\Internal\Pipeline as BasePipeline;
use Ultra\Postgres\Sql;

/**
 * @internal Doctrine executes SQL immediately. Deliver results and validations in submission order.
 * @extends BasePipeline<Result|int|Throwable, Result>
 */
final class Pipeline extends BasePipeline
{
    public function __construct(
        private readonly Doctrine $connection,
    ) {}

    public function submit(string $sql, array $params, bool $countOnly): Future
    {
        $transactional = $this->connection->isTransactionActive();
        // Validate before the next write, since Doctrine can stop before sending it.
        $this->beforeSubmit($transactional || null !== $this->transaction ? 1 : 64);
        try {
            $values = Sql::parameters($params);
            $types = self::types($params);
            $result = $countOnly
                ? (int) $this->connection->executeStatement($sql, $values, $types)
                : new Result($this->connection->executeQuery($sql, $values, $types));
        } catch (DriverException $failure) {
            $result = Connection::failure($failure, $sql, $params);
        }

        return $this->enqueue($result, $transactional);
    }

    protected function receiveOne(mixed $command): mixed
    {
        if ($command instanceof Throwable) {
            throw $command;
        }
        return $command;
    }

    protected function receiveTransaction(): void
    {
        [$result, $future] = $this->commands[0];
        $future->resolve($this->receiveOne($result));
    }

    /**
     * @param list<mixed> $params
     * @return array<non-negative-int, ParameterType>
     */
    private static function types(array $params): array
    {
        $types = [];
        foreach ($params as $index => $value) {
            if (is_bool($value)) {
                $types[$index] = ParameterType::BOOLEAN;
            } elseif (is_int($value)) {
                $types[$index] = ParameterType::INTEGER;
            } elseif (null === $value) {
                $types[$index] = ParameterType::NULL;
            }
        }
        return $types;
    }
}
