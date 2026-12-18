<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use LogicException;
use Throwable;
use Ultra\Postgres\PostgresException;

use function count;
use function rtrim;
use function strlen;

/** @internal One protocol cycle lasts until ReadyForQuery, including after ErrorResponse. */
final class Session
{
    public const string SYNC = "S\0\0\0\x04";
    public const string EXECUTE = "E\0\0\0\x09\0\0\0\0\0";
    public const string DESCRIBE = "D\0\0\0\x06P\0";

    public private(set) int $pid = 0;
    public private(set) string $transaction = 'I';
    public private(set) ?PostgresException $error = null;

    /** @var array<string, string> */
    public private(set) array $parameters = [];

    /** @var list<array{message: string, pid: int, payload: string}> */
    private array $notifications = [];

    /** @var (Closure(string): void)|null */
    public ?Closure $notice = null;

    private bool $busy = false;
    private string $closing = '';
    private ?Wire $wire;

    /** @var array<string, Columns> */
    private array $descriptions = [];

    /** @param array<string, string> $parameters */
    public function __construct(
        Wire $wire,
        private readonly ?PersistentSessions $pool = null,
        ?int $pid = null,
        array $parameters = [],
    ) {
        $this->wire = $wire;
        if (null !== $pid) {
            $this->pid = $pid;
            $this->parameters = $parameters;

            return;
        }

        while (true) {
            [$type, $body] = $wire->read();
            if ('Z' === $type) {
                $this->transaction = $body;

                return;
            }
            if ('E' === $type) {
                throw PostgresException::server($body);
            }
            $this->event($type, $body);
        }
    }

    public function __destruct()
    {
        if (null !== $this->pool) {
            $this->close();
        }
    }

    public function close(): void
    {
        $wire = $this->wire;
        if (null === $wire) {
            return;
        }

        $this->notice = null;
        $this->notifications = [];
        $this->closing = '';
        $pool = $this->pool;
        if ($this->busy || null === $pool || !$pool->available()) {
            $this->disconnect();

            return;
        }

        try {
            // DISCARD ALL must run outside a transaction, including an aborted one.
            if ('I' !== $this->transaction) {
                $this->run(Wire::frame('Q', "ROLLBACK\0"));
            }
            $this->run(Wire::frame('Q', "DISCARD ALL\0"));
        } catch (Throwable) {
            // A failed reset must never escape a destructor or return a dirty session.
            $this->disconnect();

            return;
        }

        // Old statements still reference this Session. Only transfer the clean wire.
        $this->wire = null;
        $pool->store($wire, $this->pid, $this->parameters);
    }

    private function disconnect(): void
    {
        $this->wire?->close();
        $this->wire = null;
        $this->transaction = 'I';
        $this->notice = null;
    }

    private function transport(): Wire
    {
        return $this->wire ?? throw new PostgresException('PostgreSQL connection is closed.', '08003');
    }

    public function release(string $name): void
    {
        $this->closing .= Wire::frame('C', "S{$name}\0");
    }

    private function event(string $type, string $body): void
    {
        switch ($type) {
            case 'S':
                [$key, $value] = explode("\0", $body, 3);
                $this->parameters[$key] = $value;
                if ('client_encoding' === $key && 'UTF8' !== $value) {
                    $this->transport()->fail('The PostgreSQL driver requires UTF8.');
                }

                break;
            case 'K':
                $this->pid = unpack('N', $body)[1];

                break;
            case 'A':
                [$channel, $payload] = explode("\0", substr($body, 4), 3);
                $this->notifications[] = ['message' => $channel, 'pid' => unpack('N', $body)[1], 'payload' => $payload];

                break;
            case 'N':
                if (null !== $this->notice) {
                    ($this->notice)(PostgresException::server($body)->getMessage());
                }

                break;
            case 't':
            case 'c':
                break;
            default:
                $this->transport()->fail("Unexpected PostgreSQL message '{$type}'.");
        }
    }

    /** @return array{message: string, pid: int, payload: string}|false */
    public function notification(int $timeout): array|false
    {
        if ($this->busy) {
            throw new LogicException('Connection is busy.');
        }

        $wire = $this->transport();
        $deadline = hrtime(true) + ($timeout * 1_000_000);
        while ([] === $this->notifications) {
            if (!$wire->readable($timeout)) {
                return false;
            }
            [$type, $body] = $wire->read();
            $this->event($type, $body);
            $timeout = max(0, (int) ceil(($deadline - hrtime(true)) / 1_000_000));
        }

        return array_shift($this->notifications);
    }

    private function columns(string $description): Columns
    {
        // Match the entire RowDescription, including type and table OIDs. Even identical SQL
        // can produce different columns on successive anonymous executions.
        if (isset($this->descriptions[$description])) {
            return $this->descriptions[$description];
        }

        $columns = new Columns($description);
        if (strlen($description) <= 4096) {
            if (count($this->descriptions) >= 8) {
                unset($this->descriptions[array_key_first($this->descriptions)]);
            }
            $this->descriptions[$description] = $columns;
        }

        return $columns;
    }

    /** @param iterable<string> $input */
    private function sendCopy(iterable $input): void
    {
        $wire = $this->transport();
        $buffer = '';
        foreach ($input as $chunk) {
            $buffer .= $chunk;
            if (strlen($buffer) < 32_768) {
                continue;
            }
            $wire->write(Wire::frame('d', $buffer));
            $buffer = '';
        }
        if ('' !== $buffer) {
            $wire->write(Wire::frame('d', $buffer));
        }
        $wire->write(Wire::frame('c', ''));
    }

    /**
     * @param list<Preparation|null> $pipeline Statements in execution order for a pipeline.
     * @param iterable<string>|null $input
     * @param (callable(string): void)|null $output
     * @return list<RowSet>
     */
    public function run(
        string $request,
        ?Preparation $preparation = null,
        array $pipeline = [],
        ?iterable $input = null,
        ?callable $output = null,
    ): array {
        if ($this->busy) {
            throw new LogicException('Connection is busy.');
        }

        $wire = $this->transport();
        $this->busy = true;
        $this->error = null;
        $results = [];
        $preparation ??= $pipeline[0] ?? null;
        $current = $preparation?->rowSet();
        $failure = null;
        try {
            $wire->write('' === $this->closing ? $request : $this->closing . $request);
            $this->closing = '';
            while (true) {
                [$type, $body] = $wire->read($current);
                switch ($type) {
                    case '2':
                    case '3':
                        break;
                    case '1':
                        if (null !== $preparation) {
                            $preparation->parsed = true;
                        }

                        break;
                    case 'n':
                        static $noColumns = new Columns();
                        $current = new RowSet($noColumns);
                        if (null !== $preparation) {
                            $preparation->columns = $noColumns;
                        }

                        break;
                    case 'T':
                        $columns = $this->columns($body);
                        $current = new RowSet($columns);
                        if (null !== $preparation) {
                            $preparation->columns = $columns;
                        }

                        break;
                    case 'D':
                        $current ??= new RowSet($preparation->columns ?? new Columns());
                        $current->rows[] = $body;

                        break;
                    case 'C':
                    case 'I':
                        $current ??= new RowSet($preparation->columns ?? new Columns());
                        $current->command = rtrim($body, "\0");
                        $results[] = $current;
                        $preparation = $pipeline[count($results)] ?? null;
                        $current = $preparation?->rowSet();

                        break;
                    case 'E':
                        $index = count($results) < count($pipeline) ? count($results) : null;
                        $this->error ??= PostgresException::server($body, $index);
                        if (in_array($this->error->fields['V'] ?? '', ['FATAL', 'PANIC'], true)) {
                            throw $this->error;
                        }

                        break;
                    case 'Z':
                        $this->transaction = $body;
                        if (null !== $current) {
                            // A completed result or a standalone statement description.
                            $results[] = $current;
                        }

                        break 2;
                    case 'N':
                        try {
                            $this->event($type, $body);
                        } catch (Throwable $exception) {
                            $failure ??= $exception;
                        }

                        break;
                    case 'G':
                        try {
                            if (null === $input) {
                                throw new LogicException('COPY FROM STDIN requires copyFrom().');
                            }
                            $this->sendCopy($input);
                        } catch (Throwable $exception) {
                            $failure = $exception;
                            $wire->write(Wire::frame('f', "Aborted by client\0"));
                        }

                        break;
                    case 'H':
                        if (null === $output) {
                            $failure = new LogicException('COPY TO STDOUT requires copyTo().');
                        }

                        break;
                    case 'd':
                        if (null === $failure && null !== $output) {
                            try {
                                $output($body);
                            } catch (Throwable $exception) {
                                $failure = $exception;
                            }
                        }

                        break;
                    default:
                        $this->event($type, $body);
                }
            }
        } catch (Throwable $exception) {
            $this->disconnect();

            throw $exception;
        } finally {
            $this->busy = false;
        }

        if (null !== $failure) {
            throw $failure;
        }
        if (null !== $this->error) {
            throw $this->error;
        }

        return $results;
    }
}
