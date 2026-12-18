<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use LogicException;
use Throwable;
use Ultra\Postgres\PostgresException;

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

    public function __construct(
        private readonly Wire $wire,
    ) {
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

    public function close(): void
    {
        $this->wire->close();
        $this->transaction = 'I';
        $this->notice = null;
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
                    $this->wire->fail('The PostgreSQL driver requires UTF8.');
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
            case '1':
            case '2':
            case '3':
            case 't':
            case 'n':
            case 'c':
                break;
            default:
                $this->wire->fail("Unexpected PostgreSQL message '{$type}'.");
        }
    }

    /** @return array{message: string, pid: int, payload: string}|false */
    public function notification(int $timeout): array|false
    {
        if ($this->busy) {
            throw new LogicException('Connection is busy.');
        }

        $deadline = hrtime(true) + ($timeout * 1_000_000);
        while ([] === $this->notifications) {
            if (!$this->wire->readable($timeout)) {
                return false;
            }
            [$type, $body] = $this->wire->read();
            $this->event($type, $body);
            $timeout = max(0, (int) ceil(($deadline - hrtime(true)) / 1_000_000));
        }

        return array_shift($this->notifications);
    }

    /** @param iterable<string> $input */
    private function sendCopy(iterable $input): void
    {
        $buffer = '';
        foreach ($input as $chunk) {
            $buffer .= $chunk;
            if (strlen($buffer) < 32_768) {
                continue;
            }
            $this->wire->write(Wire::frame('d', $buffer));
            $buffer = '';
        }
        if ('' !== $buffer) {
            $this->wire->write(Wire::frame('d', $buffer));
        }
        $this->wire->write(Wire::frame('c', ''));
    }

    /**
     * @param list<Columns|null> $descriptions Cached descriptions in execution order.
     * @param iterable<string>|null $input
     * @param (callable(string): void)|null $output
     * @return list<RowSet>
     */
    public function run(
        string $request,
        array $descriptions = [],
        bool $pipeline = false,
        ?iterable $input = null,
        ?callable $output = null,
    ): array {
        if ($this->busy) {
            throw new LogicException('Connection is busy.');
        }

        $this->busy = true;
        $this->error = null;
        $results = [];
        $current = null;
        $failure = null;
        try {
            $this->wire->write('' === $this->closing ? $request : $this->closing . $request);
            $this->closing = '';
            while (true) {
                [$type, $body] = $this->wire->read();
                switch ($type) {
                    case 'T':
                        $current = new RowSet(new Columns($body));

                        break;
                    case 'D':
                        $current ??= new RowSet($descriptions[count($results)] ?? new Columns());
                        $current->rows[] = $body;

                        break;
                    case 'C':
                    case 'I':
                        $current ??= new RowSet($descriptions[count($results)] ?? new Columns());
                        $current->command = rtrim($body, "\0");
                        $results[] = $current;
                        $current = null;

                        break;
                    case 'E':
                        $index = $pipeline && count($results) < count($descriptions) ? count($results) : null;
                        $this->error ??= PostgresException::server($body, $index);
                        if (in_array($this->error->fields['V'] ?? '', ['FATAL', 'PANIC'], true)) {
                            throw $this->error;
                        }

                        break;
                    case 'Z':
                        $this->transaction = $body;
                        if (null !== $current) {
                            // Describe of a named statement has no CommandComplete.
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
                            $this->wire->write(Wire::frame('f', "Aborted by client\0"));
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
            $this->close();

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
