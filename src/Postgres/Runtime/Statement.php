<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use InvalidArgumentException;
use Ultra\Postgres\Internal\Columns;
use Ultra\Postgres\Internal\Parameters;
use Ultra\Postgres\Internal\RowSet;
use Ultra\Postgres\Internal\Session;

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
        private readonly string $name,
        private readonly Parameters $parameters,
        public readonly Columns $columns,
        public readonly string $queryString,
        int $mode,
    ) {
        parent::__construct(new RowSet($columns), $mode);
    }

    private function __clone() {}

    public function __destruct()
    {
        $this->session->release($this->name);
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

            return $this->session->run($request . Session::SYNC, [$this->columns])[0];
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
     */
    public function request(Session $session, ?array $params): string
    {
        if ($this->session !== $session) {
            throw new InvalidArgumentException('Prepared statement belongs to another connection.');
        }
        if (null !== $params) {
            return $this->parameters->bind($this->name, $params) . Session::EXECUTE;
        }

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

        return $this->parameters->bind($this->name, $values, true) . Session::EXECUTE;
    }
}
