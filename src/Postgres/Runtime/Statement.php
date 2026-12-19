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
    private readonly string $bindHeader;

    /** @internal */
    public function __construct(
        private readonly Session $session,
        /** @internal */
        public readonly Preparation $preparation,
        private readonly Parameters $parameters,
        public readonly string $queryString,
        int $mode,
    ) {
        $this->bindHeader = $parameters->bindHeader($preparation->name);
        parent::__construct(new RowSet(), $mode);
    }

    private function __clone() {}

    public function __destruct()
    {
        $this->release();
    }

    /** Queue Close even if an exception trace still holds this statement. The next use prepares it again. */
    public function release(): void
    {
        $preparation = $this->preparation;
        if (null !== $preparation->pending && '' !== $preparation->name) {
            $preparation->pending->releases[$preparation->name] = $this;

            return;
        }
        if ('' !== $preparation->name && $preparation->parsed) {
            $this->session->release($preparation->name);
            $preparation->parsed = false;
            $preparation->columns = null;
        }
    }

    public Columns $columns {
        get {
            $preparation = $this->preparation;
            if (null !== $preparation->columns) {
                return $preparation->columns;
            }

            $this->error = null;
            $request =
                $preparation->parse($this->parameters->sql)
                . Wire::frame('D', "S{$preparation->name}\0")
                . Session::SYNC;
            try {
                return $this->session->run($request, $preparation)->columns;
            } catch (PostgresException $exception) {
                $this->error = $exception;

                throw $exception;
            }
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
            $request = $this->request($this->encodeBind($this->session, $params));

            return $this->session->run($request, $this->preparation);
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
    public function encodeBind(Session $session, ?array $params): string
    {
        if ($this->session !== $session) {
            throw new InvalidArgumentException('Prepared statement belongs to another connection.');
        }

        return null === $params
            ? $this->parameters->bind($this->bindHeader, $this->values, $this->types)
            : $this->parameters->bind($this->bindHeader, $params);
    }

    /**
     * @internal Reuse an encoded Bind across a group boundary without reading streams twice.
     * @param array<string, true>|null $pending Names scheduled in the pipeline, or null to include Sync.
     * @param-out ($pending is null ? null : array<string, true>) $pending
     */
    public function request(string $bind, ?array &$pending = null): string
    {
        $preparation = $this->preparation;
        $name = $preparation->name;
        $execute = null === $pending ? Session::EXECUTE . Session::SYNC : Session::EXECUTE;
        if ('' !== $name) {
            if (null !== $preparation->columns || isset($pending[$name])) {
                return $bind . $execute;
            }
            if (null !== $pending) {
                $pending[$name] = true;
            }
        }

        return $preparation->parse($this->parameters->sql) . $bind . Session::DESCRIBE . $execute;
    }
}
