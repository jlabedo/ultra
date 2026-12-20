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
    /** Local state until the first ReadyForQuery reports the server's transaction status. */
    private const string BEGIN_SENT = 'B';

    public private(set) int $pid = 0;
    public private(set) string $transaction = 'I';
    public private(set) ?PostgresException $error = null;

    /** @var array<string, string> */
    public private(set) array $parameters = [];

    /** @var list<array{message: string, pid: int, payload: string}> */
    private array $notifications = [];

    /** @var (Closure(string): void)|null */
    public ?Closure $notice = null;

    /** Pending replies reserve the session. True while reading a reply. */
    private PipelineGroup|true|null $busy = null;
    private string $closing = '';
    private ?Wire $wire;

    /** @var array<string, array{string, Columns}> */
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
            $body = $wire->read();
            $type = $wire->type;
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
        if (null !== $this->busy || self::BEGIN_SENT === $this->transaction || null === $pool || !$pool->available()) {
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

    /** Start an extended exchange without a Sync, leaving the first group open. */
    public function begin(string $request): void
    {
        if (null !== $this->busy) {
            throw new LogicException('Connection is busy.');
        }
        try {
            $this->transport()->write($this->closing . $request);
            $this->closing = '';
            $this->transaction = self::BEGIN_SENT;
        } catch (Throwable $failure) {
            $this->disconnect();
            throw $failure;
        }
    }

    public function confirmBegin(): void
    {
        if (self::BEGIN_SENT === $this->transaction) {
            $this->run(self::SYNC, pipeline: []);
        }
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
        if (null !== $this->busy) {
            throw new LogicException('Connection is busy.');
        }

        $this->confirmBegin();
        $wire = $this->transport();
        $deadline = hrtime(true) + ($timeout * 1_000_000);
        while ([] === $this->notifications) {
            if (!$wire->readable($timeout)) {
                return false;
            }
            $body = $wire->read();
            $type = $wire->type;
            $this->event($type, $body);
            $timeout = max(0, (int) ceil(($deadline - hrtime(true)) / 1_000_000));
        }

        return array_shift($this->notifications);
    }

    private function columns(string $description): Columns
    {
        if (isset($this->descriptions[$description])) {
            return $this->descriptions[$description][1];
        }

        $columns = new Columns($description);
        if (strlen($description) <= 4096) {
            if (count($this->descriptions) >= 8) {
                unset($this->descriptions[array_key_first($this->descriptions)]);
            }
            // NoData has an empty body. Even a zero-column RowDescription includes a field count.
            $header = Wire::PARSE_BIND_COMPLETE . Wire::frame('' === $description ? 'n' : 'T', $description);
            $this->descriptions[$description] = [$header, $columns];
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

    public function releasePipeline(PipelineGroup $owner): void
    {
        if ($this->busy === $owner) {
            if ($owner->pending()) {
                // A discarded exchange must never hand unread replies to the next caller.
                $this->disconnect();
            }
            $this->busy = null;
        }
    }

    public function send(PipelineGroup $owner, string $request, bool $first): void
    {
        if (null !== $this->busy && $this->busy !== $owner) {
            throw new LogicException('Connection is busy.');
        }
        try {
            $this->busy = $owner;
            // Close statements only at the start of a cycle. An earlier error skips frames until Sync.
            if ($first && '' !== $this->closing) {
                $request = $this->closing . $request;
                $this->closing = '';
            }
            $this->transport()->submit($request, $first, last: $owner->independent);
        } catch (Throwable $failure) {
            $this->disconnect();

            throw $failure;
        }
    }

    /**
     * @param list<Preparation|null>|null $pipeline Statements in execution order for a pipeline.
     * @param iterable<string>|null $input
     * @param (callable(string): void)|null $output
     * @return ($pipeline is null ? RowSet : list<RowSet>)
     */
    public function run(
        string $request,
        ?Preparation $preparation = null,
        ?array $pipeline = null,
        ?iterable $input = null,
        ?callable $output = null,
        ?PipelineGroup $group = null,
    ): RowSet|array {
        if ($this->busy !== $group) {
            throw new LogicException('Connection is busy.');
        }

        // A synchronous operation (including a previously prepared statement) owns its own cycle.
        if (null === $pipeline) {
            $this->confirmBegin();
        }
        $starting = self::BEGIN_SENT === $this->transaction;
        $wire = $this->transport();
        $this->busy = true;
        $this->error = null;
        $results = [];
        $preparation ??= $starting ? null : $pipeline[0] ?? null;
        $current = $preparation?->rowSet();
        $failure = null;
        try {
            if (null === $group && '' !== $this->closing) {
                $request = $this->closing . $request;
                $this->closing = '';
            }
            if (null === $pipeline) {
                $wire->write($request);
            } elseif ('' !== $request) {
                // Even a small batch can fill both sockets before its final Sync.
                $wire->submit($request, first: null === $group, last: true);
            }
            while (true) {
                $body = $wire->read($current, null === $preparation ? $this->descriptions : null);
                $type = $wire->type;
                // After buffered rows the usual next message is ReadyForQuery or CommandComplete.
                switch ($type) {
                    case 'Z':
                        $this->transaction = $body;
                        break 2;
                    case 'C':
                    case 'I':
                        if ($starting) {
                            // BEGIN is outside the user command list and its diagnostic indexes.
                            $starting = false;
                        } else {
                            $current ??= new RowSet($preparation->columns ?? new Columns());
                            $current->command = rtrim($body, "\0");
                            $results[] = $current;
                        }
                        $preparation = $pipeline[count($results)] ?? null;
                        $current = $preparation?->rowSet();

                        break;
                    case '2':
                    case '3':
                        break;
                    case '1':
                        if (null !== $preparation) {
                            $preparation->parsed = true;
                        }

                        break;
                    case 'n':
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
                    case 'E':
                        $index =
                            !$starting && null !== $pipeline && count($results) < count($pipeline)
                                ? count($results)
                                : null;
                        $this->error ??= PostgresException::server(
                            $body,
                            $index,
                            null === $pipeline
                                ? []
                                : array_map(static fn(RowSet $set): int => $set->rowCount(), $results),
                        );
                        if ($starting) {
                            $this->error->withQuery('BEGIN', []);
                        }
                        if (in_array($this->error->fields['V'] ?? '', ['FATAL', 'PANIC'], true)) {
                            throw $this->error;
                        }

                        break;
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
            $this->busy = $group;
        }

        if (null !== $failure) {
            throw $failure;
        }
        if (null !== $this->error) {
            if (null !== $group) {
                $group->completed = $results;
            }
            throw $this->error;
        }

        // The wire normally consumes CommandComplete and ReadyForQuery together.
        // Return that result directly, also covering a standalone Describe.
        if (null === $pipeline && [] === $results) {
            return $current ?? throw new PostgresException('Missing PostgreSQL result.');
        }
        if (null !== $current) {
            $results[] = $current;
        }
        if (null !== $pipeline) {
            return $results;
        }

        // Only simple queries expose successive commands through nextRowset().
        for ($i = 1; isset($results[$i]); ++$i) {
            $results[$i - 1]->next = $results[$i];
        }

        return $results[0];
    }
}
