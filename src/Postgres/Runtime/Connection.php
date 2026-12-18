<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use Closure;
use InvalidArgumentException;
use LogicException;
use Ultra\Postgres\Internal\Columns;
use Ultra\Postgres\Internal\Parameters;
use Ultra\Postgres\Internal\PersistentSessions;
use Ultra\Postgres\Internal\Session;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres\Internal\Wire;

final class Connection
{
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

    public function prepare(string $sql): Statement
    {
        self::rejectCopy($sql);
        $parameters = Parameters::parse($sql);
        $name = 'ultra_' . ++$this->sequence;
        $request = Wire::frame('P', $name . "\0" . $parameters->sql . "\0\0\0");
        $results = $this->session->run($request . Wire::frame('D', "S{$name}\0") . Session::SYNC);

        $columns = [] === $results ? new Columns() : $results[0]->columns;

        return new Statement($this->session, $name, $parameters, $columns, $sql, $this->fetchMode);
    }

    /** @param array<array-key, mixed>|int $params Parameters or a Result::FETCH_* mode. */
    public function query(string $sql, array|int $params = []): Result
    {
        if (is_int($params)) {
            Result::checkMode($params);
        }
        $request = is_array($params) && [] !== $params
            ? self::extended($sql, $params) . Session::SYNC
            : self::simple($sql);
        $sets = $this->session->run($request);
        $count = count($sets);
        for ($i = 1; $i < $count; ++$i) {
            $sets[$i - 1]->next = $sets[$i];
        }

        return new Result($sets[0], is_int($params) ? $params : $this->fetchMode);
    }

    /** @param array<array-key, mixed> $params */
    public function exec(string $sql, array $params = []): int
    {
        $result = $this->query($sql, $params);
        do {
            $count = $result->rowCount();
        } while ($result->nextRowset());

        return $count;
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
        $columns = [];
        foreach ($queries as $item) {
            [$query, $params] = is_array($item) ? $item : [$item, null];
            if ($query instanceof Statement) {
                $request .= $query->request($this->session, $params);
                $columns[] = $query->columns;
            } else {
                $request .= self::extended($query, $params ?? []);
                $columns[] = null;
            }
        }

        $request .= Session::SYNC;
        $results = $this->session->run($request, $columns, true);
        $mode = $this->fetchMode;

        return array_map(static fn($set): Result => new Result($set, $mode), $results);
    }

    private static function simple(string $sql): string
    {
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('SQL contains a zero byte.');
        }

        return Wire::frame('Q', $sql . "\0");
    }

    /** COPY FROM switches the server to a different protocol before it reads the next Bind. */
    private static function rejectCopy(string $sql): void
    {
        if (false === stripos($sql, 'copy')) {
            return;
        }

        $comments = '/\A(?:[\s;]++|--[^\r\n]*+|(?<block>\/\*(?:[^*\/]++|\/(?!\*)|\*(?!\/)|(?&block))*\*\/))*COPY\b/i';
        if (0 !== preg_match($comments, $sql)) {
            throw new InvalidArgumentException('Use copyFrom() or copyTo() outside a pipeline.');
        }
    }

    /** @param array<array-key, mixed> $values */
    private static function extended(string $sql, array $values): string
    {
        self::rejectCopy($sql);
        if ([] === $values) {
            if (str_contains($sql, "\0")) {
                throw new InvalidArgumentException('SQL contains a zero byte.');
            }
            $bind = "B\0\0\0\x0c\0\0\0\0\0\0\0\0";
        } else {
            $parameters = Parameters::parse($sql);
            $sql = $parameters->sql;
            $bind = $parameters->bind('', $values);
        }

        return Wire::frame('P', "\0" . $sql . "\0\0\0") . $bind . Session::DESCRIBE . Session::EXECUTE;
    }

    public function inTransaction(): bool
    {
        return 'I' !== $this->session->transaction;
    }

    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) {
            throw new LogicException('A transaction is already active.');
        }
        $this->exec('BEGIN');

        return true;
    }

    public function commit(): bool
    {
        if (!$this->inTransaction()) {
            throw new LogicException('No active transaction.');
        }
        if ('E' === $this->session->transaction) {
            throw new LogicException('Transaction failed and must be rolled back.');
        }
        $this->exec('COMMIT');

        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->inTransaction()) {
            throw new LogicException('No active transaction.');
        }
        $this->exec('ROLLBACK');

        return true;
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

        return new Result($result[0])->rowCount();
    }

    /** @param callable(string): void $consume */
    public function copyTo(string $sql, callable $consume): int
    {
        $result = $this->session->run(self::simple($sql), output: $consume);

        return new Result($result[0])->rowCount();
    }
}
