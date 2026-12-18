<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use InvalidArgumentException;
use Ultra\Postgres\Internal\Columns;
use Ultra\Postgres\Internal\Parameters;
use Ultra\Postgres\Internal\Preparation;
use Ultra\Postgres\Internal\RowSet;
use Ultra\Postgres\Internal\Session;
use Ultra\Postgres\Internal\Wire;

final class Statement extends Result
{
    public const int PARAM_NULL = 0;
    public const int PARAM_INT = 1;
    public const int PARAM_STR = 2;
    public const int PARAM_LOB = 3;
    public const int PARAM_BOOL = 5;

    /** @var array<int, mixed> */
    private array $values = [];

    /** @var array<int, int|null> */
    private array $types = [];

    private ?PostgresException $error = null;

    /** @internal */
    public function __construct(
        private readonly Session $session,
        /** @internal */
        public readonly Preparation $preparation,
        private readonly Parameters $parameters,
        public readonly string $queryString,
        int $mode,
    ) {
        parent::__construct(new RowSet(), $mode);
    }

    private function __clone() {}

    public function __destruct()
    {
        if ('' !== $this->preparation->name && $this->preparation->parsed) {
            $this->session->release($this->preparation->name);
        }
    }

    public Columns $columns {
        get {
            $preparation = $this->preparation;
            if (null === $preparation->columns) {
                $this->error = null;
                $request =
                    $preparation->parse($this->parameters->sql)
                    . Wire::frame('D', "S{$preparation->name}\0")
                    . Session::SYNC;
                try {
                    $this->session->run($request, [$preparation]);
                } catch (PostgresException $exception) {
                    $this->error = $exception;

                    throw $exception;
                }
            }

            return $preparation->columns ?? throw new PostgresException('Missing PostgreSQL statement description.');
        }
    }

    public function columnCount(): int
    {
        return count($this->columns->names);
    }

    public function getColumnMeta(int $column): array|false
    {
        return $this->columns->metadata[$column] ?? false;
    }

    public function bindValue(int|string $param, mixed $value, ?int $type = null): bool
    {
        $index = $this->parameters->index($param);
        unset($this->values[$index]);
        $this->values[$index] = $value;
        $this->types[$index] = $type;

        return true;
    }

    public function bindParam(int|string $param, mixed &$value, ?int $type = null): bool
    {
        $index = $this->parameters->index($param);
        $this->values[$index] = &$value;
        $this->types[$index] = $type;

        return true;
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->resetRows($this->executeRows($params));

        return true;
    }

    /** @param array<array-key, mixed>|null $params */
    public function executeQuery(?array $params = null): Result
    {
        return new Result($this->executeRows($params), $this->mode);
    }

    /** @param array<array-key, mixed>|null $params */
    private function executeRows(?array $params): RowSet
    {
        $this->error = null;
        try {
            $request = $this->request($this->session, $params);

            return $this->session->run($request . Session::SYNC, [$this->preparation])[0];
        } catch (PostgresException $exception) {
            $this->closeCursor();
            $this->error = $exception;

            throw $exception;
        }
    }

    public function errorCode(): string
    {
        return $this->error->sqlState ?? '00000';
    }

    /** @return array{string, null, string|null} */
    public function errorInfo(): array
    {
        return [$this->errorCode(), null, $this->error?->getMessage()];
    }

    /**
     * @internal
     * @param array<array-key, mixed>|null $params
     * @param array<string, true>|null $pending Names already scheduled in this pipeline.
     */
    public function request(Session $session, ?array $params, ?array &$pending = null): string
    {
        if ($this->session !== $session) {
            throw new InvalidArgumentException('Prepared statement belongs to another connection.');
        }
        $preparation = $this->preparation;
        $name = $preparation->name;
        $bind = null === $params
            ? $this->parameters->bind($name, $this->boundValues(), true)
            : $this->parameters->bind($name, $params);

        if ('' !== $name) {
            if (null !== $preparation->columns || isset($pending[$name])) {
                return $bind . Session::EXECUTE;
            }
            if (null !== $pending) {
                $pending[$name] = true;
            }
        }

        return $preparation->parse($this->parameters->sql) . $bind . Session::DESCRIBE . Session::EXECUTE;
    }

    /** @return array<int, mixed> */
    private function boundValues(): array
    {
        $values = [];
        foreach ($this->values as $index => $value) {
            if (null === $value) {
                $values[$index] = null;
                continue;
            }
            $values[$index] = match ($this->types[$index]) {
                null => $value,
                self::PARAM_NULL => null,
                self::PARAM_INT => (int) $value,
                self::PARAM_STR => (string) $value,
                self::PARAM_LOB => Parameters::binary($value),
                self::PARAM_BOOL => boolval($value),
                default => throw new InvalidArgumentException('Unsupported parameter type.'),
            };
        }

        return $values;
    }
}
