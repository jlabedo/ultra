<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use InvalidArgumentException;
use LogicException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

use function count;
use function is_int;
use function str_contains;
use function strlen;

/** @internal Synchronous protocol operations shared with the Doctrine driver. */
final class Client implements TransactionManager
{
    use ManagesTransactions;

    private bool $rollbackOnly = false;

    public const int ATTR_TIMEOUT = 2;
    public const int ATTR_ERRMODE = 3;
    public const int ATTR_SERVER_VERSION = 4;
    public const int ATTR_PERSISTENT = 12;
    public const int ATTR_DRIVER_NAME = 16;
    public const int ATTR_DEFAULT_FETCH_MODE = 19;
    public const int ATTR_EMULATE_PREPARES = 20;
    public const int ERRMODE_EXCEPTION = 2;

    private readonly Session $session;
    private readonly int $timeout;
    private readonly bool $persistent;
    private int $fetchMode = Result::FETCH_ASSOC;
    private int $sequence = 0;

    /** @var array<array-key, Parameters> Local marker layouts only. No bound values or server state. */
    private array $parameters = [];

    /**
     * @param string|array<string, string> $dsn
     * @param array<int, mixed> $options
     */
    public function __construct(
        #[\SensitiveParameter]
        string|array $dsn,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        array $options = [],
    ) {
        $config = is_array($dsn) ? $dsn : Startup::options($dsn);
        $default = getenv('PGUSER');
        $user = $username ?? $config['user'] ?? (false === $default ? get_current_user() : $default);
        $this->timeout = (int) ($options[self::ATTR_TIMEOUT] ?? $config['connect_timeout'] ?? 30);
        if ($this->timeout <= 0) {
            throw new InvalidArgumentException('Expected a positive timeout in seconds.');
        }
        $this->persistent = in_array(
            $options[self::ATTR_PERSISTENT] ?? $config['persistent'] ?? false,
            [true, 1, '1', 'true', 'on', 'yes'],
            true,
        );
        unset($options[self::ATTR_TIMEOUT], $options[self::ATTR_PERSISTENT]);
        foreach ($options as $attribute => $value) {
            $this->setAttribute($attribute, $value);
        }
        $password ??= $config['password'] ?? '';
        $pool = $this->persistent ? new PersistentSessions($config, $user, $password, $this->timeout) : null;
        $idle = $pool?->take();
        if (null !== $idle) {
            [$wire, $pid, $parameters] = $idle;
            $this->session = new Session($wire, $pool, $pid, $parameters);

            return;
        }

        $wire = new Wire($config, $this->timeout);
        Startup::authenticate($wire, $config, $user, $password);
        $this->session = new Session($wire, $pool);
    }

    private function __clone() {}

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            self::ATTR_DRIVER_NAME => 'pgsql',
            self::ATTR_SERVER_VERSION => $this->parameterStatus('server_version'),
            self::ATTR_PERSISTENT => $this->persistent,
            self::ATTR_TIMEOUT => $this->timeout,
            self::ATTR_DEFAULT_FETCH_MODE => $this->fetchMode,
            self::ATTR_ERRMODE => self::ERRMODE_EXCEPTION,
            self::ATTR_EMULATE_PREPARES => false,
            default => throw new InvalidArgumentException('Unsupported connection attribute.'),
        };
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        if (self::ATTR_DEFAULT_FETCH_MODE === $attribute && is_int($value)) {
            Result::checkMode($value);
            $this->fetchMode = $value;

            return true;
        }
        if (self::ATTR_ERRMODE === $attribute && self::ERRMODE_EXCEPTION === $value) {
            return true;
        }
        if (self::ATTR_EMULATE_PREPARES === $attribute && false === $value) {
            return true;
        }

        throw new InvalidArgumentException('Unsupported connection attribute or value.');
    }

    public function close(): void
    {
        $this->session->close();
    }

    /** Close idle connections only. Active clients keep exclusive ownership of their sessions. */
    public static function clearPersistentConnections(): void
    {
        PersistentSessions::clear();
    }

    public function prepare(string $sql, bool $named = true): Statement
    {
        $parameters = $this->parameters($sql);

        return new Statement(
            $this->session,
            new Preparation($named ? 'ultra_' . ++$this->sequence : ''),
            $parameters,
            $sql,
            $this->fetchMode,
        );
    }

    /** @param array<array-key, mixed>|int $params Parameters or a Result::FETCH_* mode. */
    public function query(string $sql, array|int $params = []): Result
    {
        if (is_int($params)) {
            Result::checkMode($params);

            return new Result($this->queryRows($sql), $params);
        }

        return new Result($this->queryRows($sql, $params), $this->fetchMode);
    }

    /**
     * @internal Used directly by the DBAL driver.
     * @param array<array-key, mixed> $params
     */
    public function queryRows(string $sql, array $params = []): RowSet
    {
        $request = [] === $params ? self::simple($sql) : $this->parameters($sql)->anonymous($params);

        return $this->session->run($request);
    }

    /** @param array<array-key, mixed> $params */
    public function exec(string $sql, array $params = []): int
    {
        $result = $this->queryRows($sql, $params);
        while (null !== $result->next) {
            $result = $result->next;
        }

        return $result->rowCount();
    }

    /** @internal Reserve the session until all pending replies have been read. */
    public function pipelineGroup(): PipelineGroup
    {
        if ('E' === $this->session->transaction) {
            throw new LogicException('Transaction failed and must be rolled back.');
        }

        return new PipelineGroup($this, $this->session);
    }

    /**
     * One extended-protocol cycle. All Bind values are validated before the first write.
     *
     * @param list<string|Statement|array{string|Statement, array<array-key, mixed>}> $queries
     * @return list<Result>
     */
    public function pipeline(array $queries): array
    {
        if ([] === $queries) {
            return [];
        }

        $request = '';
        $preparations = [];
        $pending = [];
        foreach ($queries as $item) {
            [$query, $params] = is_array($item) ? $item : [$item, null];
            if ($query instanceof Statement) {
                $request .= $query->request($query->encodeBind($this->session, $params), $pending);
                $preparations[] = $query->preparation;
            } else {
                $request .= $this->extended($query, $params ?? []);
                $preparations[] = null;
            }
        }

        $request .= Session::SYNC;
        $results = [];
        foreach ($this->session->run($request, pipeline: $preparations) as $set) {
            $results[] = new Result($set, $this->fetchMode);
        }

        return $results;
    }

    private static function simple(string $sql): string
    {
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('SQL contains a zero byte.');
        }

        return Wire::frame('Q', $sql . "\0");
    }

    /** @internal Compile marker positions for the DBAL adapter without creating a native cursor. */
    public function parameters(string $sql): Parameters
    {
        if (isset($this->parameters[$sql])) {
            return $this->parameters[$sql];
        }

        $parameters = Parameters::parse($sql);
        // Keep a bounded set of common templates. Large generated batches are rarely repeated.
        if (strlen($sql) <= 8192 && $parameters->count <= 256) {
            if (count($this->parameters) >= 64) {
                unset($this->parameters[array_key_first($this->parameters)]);
            }
            $this->parameters[$sql] = $parameters;
        }

        return $parameters;
    }

    /**
     * @internal Execute an anonymous statement with values indexed by bind position.
     * @param array<int, mixed> $values
     * @param array<int, int> $types
     */
    public function executeBound(Parameters $parameters, array $values, array $types): RowSet
    {
        return $this->session->run($parameters->anonymous($values, $types));
    }

    /**
     * @internal Encode one anonymous command without Sync.
     * @param array<array-key, mixed> $values
     */
    public function extended(string $sql, array $values): string
    {
        if ([] !== $values) {
            return $this->parameters($sql)->anonymous($values, pipeline: true);
        }

        Parameters::rejectCopy($sql);
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('SQL contains a zero byte.');
        }
        $bind = "B\0\0\0\x0c\0\0\0\0\0\0\0\0";

        return Wire::frame('P', "\0" . $sql . "\0\0\0") . $bind . Session::DESCRIBE . Session::EXECUTE;
    }

    public function isTransactionActive(): bool
    {
        return 'I' !== $this->session->transaction;
    }

    public function beginTransaction(): void
    {
        if ($this->isTransactionActive()) {
            throw new LogicException('A transaction is already active.');
        }
        $this->session->begin($this->extended('BEGIN', []));
        $this->rollbackOnly = false;
    }

    public function confirmBegin(): void
    {
        $this->session->confirmBegin();
    }

    public function commit(): void
    {
        if (!$this->isTransactionActive()) {
            throw new LogicException('No active transaction.');
        }
        if ('E' === $this->session->transaction) {
            throw new LogicException('Transaction failed and must be rolled back.');
        }
        if ($this->rollbackOnly) {
            throw new LogicException('The transaction is marked rollback-only.');
        }
        $this->exec('COMMIT');
    }

    public function rollBack(): void
    {
        if (!$this->isTransactionActive()) {
            throw new LogicException('No active transaction.');
        }
        $this->exec('ROLLBACK');
        $this->rollbackOnly = false;
    }

    public function setRollbackOnly(): void
    {
        if (!$this->isTransactionActive()) {
            throw new LogicException('No active transaction.');
        }
        $this->rollbackOnly = true;
    }

    public function lastInsertId(?string $name = null): string
    {
        $value = null === $name
            ? $this->query('SELECT pg_catalog.lastval()')->fetchColumn()
            : $this->query('SELECT pg_catalog.currval(?::regclass)', [$name])->fetchColumn();

        return (string) $value;
    }

    public function quote(string $value, int $type = Statement::PARAM_STR): string
    {
        if (Statement::PARAM_LOB === $type) {
            return "pg_catalog.decode('" . bin2hex($value) . "', 'hex')";
        }
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('PostgreSQL text cannot contain a zero byte.');
        }

        return "E'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'";
    }

    public function escapeIdentifier(string $identifier): string
    {
        if (str_contains($identifier, "\0")) {
            throw new InvalidArgumentException('Identifier contains a zero byte.');
        }

        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function errorCode(): string
    {
        return $this->session->error->sqlState ?? '00000';
    }

    /** @return array{string, null, string|null} */
    public function errorInfo(): array
    {
        return [$this->errorCode(), null, $this->session->error?->getMessage()];
    }

    public function getPid(): int
    {
        return $this->session->pid;
    }

    public function parameterStatus(string $name): ?string
    {
        return $this->session->parameters[$name] ?? null;
    }

    /** @return array{message: string, pid: int, payload: string}|false */
    public function getNotify(int $timeoutMilliseconds = 0): array|false
    {
        if ($timeoutMilliseconds < 0) {
            throw new InvalidArgumentException('Expected a non-negative timeout in milliseconds.');
        }

        return $this->session->notification($timeoutMilliseconds);
    }

    /** @param (callable(string): void)|null $callback */
    public function setNoticeCallback(?callable $callback): void
    {
        $this->session->notice = null === $callback ? null : Closure::fromCallable($callback);
    }

    public function lobCreate(): int
    {
        return (int) $this->query('SELECT pg_catalog.lo_create(0)')->fetchColumn();
    }

    public function lobWrite(int $oid, string $data, int $offset = 0): void
    {
        $this->query('SELECT pg_catalog.lo_put(?, ?, ?)', [$oid, $offset, Parameters::binary($data)]);
    }

    public function lobRead(int $oid, int $offset, int $length): string
    {
        return (string) $this->query('SELECT pg_catalog.lo_get(?, ?, ?)', [$oid, $offset, $length])->fetchColumn();
    }

    public function lobUnlink(int $oid): bool
    {
        return 1 === $this->query('SELECT pg_catalog.lo_unlink(?)', [$oid])->fetchColumn();
    }

    /** @param iterable<string> $chunks */
    public function copyFrom(string $sql, iterable $chunks): int
    {
        $result = $this->session->run(self::simple($sql), input: $chunks);

        return $result->rowCount();
    }

    /** @param callable(string): void $consume */
    public function copyTo(string $sql, callable $consume): int
    {
        $result = $this->session->run(self::simple($sql), output: $consume);

        return $result->rowCount();
    }
}
