<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use InvalidArgumentException;
use Ultra\Postgres\PostgresException;

use function is_resource;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;
use function unpack;

/** @internal Buffered PostgreSQL v3 message transport. */
final class Wire
{
    public const string PARSE_BIND_COMPLETE = "1\0\0\0\x04" . self::BIND_COMPLETE;

    private const string BIND_COMPLETE = "2\0\0\0\x04";
    private const string READY_HEADER = "Z\0\0\0\x05";

    /** Type of the message returned by read(). */
    public private(set) string $type;

    private string $buffer = '';
    private int $offset = 0;
    private readonly bool $nativeLengths;

    /** @var resource */
    private $socket;

    /** @param array<string, string> $options */
    public function __construct(
        #[\SensitiveParameter]
        array $options,
        private readonly int $timeout,
    ) {
        $this->nativeLengths = extension_loaded('binary') && function_exists('Binary\\read_uint32_be');
        $host = $options['host'] ?? 'localhost';
        $port = (int) ($options['port'] ?? 5432);
        $unix = str_starts_with($host, '/');
        $local = $unix || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        $mode = $options['sslmode'] ?? ($local ? 'disable' : 'verify-full');
        if (!in_array($mode, ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
            throw new InvalidArgumentException('Unsupported sslmode.');
        }

        $context = stream_context_create();
        if ('disable' !== $mode) {
            $ssl = [
                'verify_peer' => in_array($mode, ['verify-ca', 'verify-full'], true),
                'verify_peer_name' => 'verify-full' === $mode,
                'peer_name' => trim($host, '[]'),
            ];
            foreach (['sslrootcert' => 'cafile', 'sslcert' => 'local_cert', 'sslkey' => 'local_pk'] as $key => $name) {
                if (!isset($options[$key])) {
                    continue;
                }
                $ssl[$name] = $options[$key];
            }
            stream_context_set_options($context, ['ssl' => $ssl]);
        }
        stream_context_set_option($context, 'socket', 'tcp_nodelay', true);
        if (!$unix && str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = "[{$host}]";
        }
        $address = $unix ? "unix://{$host}/.s.PGSQL.{$port}" : "tcp://{$host}:{$port}";
        set_error_handler(static function (int $severity, string $message): never {
            throw new PostgresException($message, '08001');
        }, E_WARNING);
        try {
            $this->connect($address, $context, $mode);
        } finally {
            restore_error_handler();
        }
    }

    /** @param resource $context */
    private function connect(string $address, $context, string $mode): void
    {
        $code = 0;
        $error = '';
        $socket = stream_socket_client($address, $code, $error, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if (false === $socket) {
            throw new PostgresException("PostgreSQL connection failed ({$code}) {$error}", '08001');
        }
        $this->socket = $socket;
        stream_set_timeout($socket, $this->timeout);

        if ('disable' !== $mode) {
            $this->write(pack('NN', 8, 80_877_103));
            $reply = fread($socket, 1);
            if ('N' === $reply && 'prefer' === $mode) {
                return;
            }
            if (
                'S' !== $reply
                || 0 !== stream_get_meta_data($socket)['unread_bytes']
                || !extension_loaded('openssl')
                || true !== stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
            ) {
                $this->fail('PostgreSQL TLS negotiation failed.');
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    public function fail(string $reason): never
    {
        $this->close();

        throw new PostgresException($reason);
    }

    public static function frame(string $type, string $payload): string
    {
        return $type . pack('N', strlen($payload) + 4) . $payload;
    }

    public function write(string $bytes): void
    {
        if (!is_resource($this->socket)) {
            throw new PostgresException('PostgreSQL connection is closed.', '08003');
        }

        $length = strlen($bytes);
        if ($length <= 16_384) {
            $written = fwrite($this->socket, $bytes);
            if ($written === $length) {
                return;
            }
            if (!$written) {
                $this->fail('PostgreSQL write failed.');
            }
            $bytes = substr($bytes, $written);
        }

        $this->submit($bytes, true, true);
    }

    /** Keep the socket non-blocking from the first pipeline byte through the final Sync. */
    public function submit(string $bytes, bool $first, bool $last = false): void
    {
        if ($first && !stream_set_blocking($this->socket, false)) {
            $this->fail('Cannot start a non-blocking PostgreSQL exchange.');
        }
        $sent = fwrite($this->socket, $bytes);
        if (false === $sent) {
            $this->fail('PostgreSQL write failed.');
        }
        if ($sent < strlen($bytes)) {
            $this->duplex($bytes, $sent);
        }
        if ($last && !stream_set_blocking($this->socket, true)) {
            $this->fail('Cannot resume blocking PostgreSQL reads.');
        }
    }

    /** Drain early results while sending the remaining bytes, without copying the entire tail. */
    private function duplex(string $bytes, int $offset): void
    {
        $socket = $this->socket;
        $length = strlen($bytes);
        while ($offset < $length) {
            $read = [$socket];
            $write = [$socket];
            $except = null;
            if (!stream_select($read, $write, $except, $this->timeout)) {
                $this->fail('PostgreSQL transfer interrupted or timed out.');
            }
            if ([] !== $read) {
                $chunk = fread($socket, 65_536);
                if (false === $chunk || '' === $chunk && feof($socket)) {
                    $this->fail('PostgreSQL read failed.');
                }
                $this->buffer .= $chunk;
            }
            if ([] !== $write) {
                $sent = fwrite($socket, substr($bytes, $offset, 65_536));
                if (false === $sent || 0 === $sent && feof($socket)) {
                    $this->fail('PostgreSQL write failed.');
                }
                $offset += $sent;
            }
        }
    }

    public function readable(int $milliseconds): bool
    {
        if (!is_resource($this->socket)) {
            throw new PostgresException('PostgreSQL connection is closed.', '08003');
        }
        if ($this->offset < strlen($this->buffer)) {
            return true;
        }

        $read = [$this->socket];
        $write = null;
        $except = null;
        $ready = stream_select($read, $write, $except, intdiv($milliseconds, 1000), ($milliseconds % 1000) * 1000);
        if (false === $ready) {
            $this->fail('PostgreSQL notification wait failed.');
        }

        return $ready > 0;
    }

    /**
     * Append consecutive DataRow bodies directly to the result, stopping for any
     * message the session must handle, including notices between rows.
     * Consume an adjacent BindComplete with ParseComplete and fold a final
     * CommandComplete into the result when ReadyForQuery is already buffered.
     * Return the payload and keep its type on the wire to avoid allocating a pair.
     *
     * @param array<string, array{string, Columns}>|null $headers Cached anonymous responses, keyed by description.
     */
    public function read(?RowSet &$result = null, ?array $headers = null): string
    {
        $buffer = $this->buffer;
        $offset = $this->offset;
        if ('' === $buffer) {
            $buffer = fread($this->socket, 8192);
            if (false === $buffer || '' === $buffer) {
                $this->fail('PostgreSQL connection lost or read timed out.');
            }
        }

        // The entire anonymous response header must match, including type and table OIDs.
        // Partial headers and interleaved notices fall through to normal frame processing.
        if (null !== $headers && 0 === $offset && '1' === $buffer[0]) {
            foreach ($headers as [$header, $columns]) {
                if (!str_starts_with($buffer, $header)) {
                    continue;
                }
                $result = new RowSet($columns);
                $offset = strlen($header);

                break;
            }
        }

        while (true) {
            if (($offset + 5) > strlen($buffer)) {
                $buffer = $this->fill($buffer, $offset, 5);
                $offset = 0;
            }
            $type = $buffer[$offset];
            // Skip BindComplete if the next header and the statement description are available.
            if (
                '2' === $type
                && null !== $result
                && ($offset + 10) <= strlen($buffer)
                && self::BIND_COMPLETE === substr($buffer, $offset, 5)
            ) {
                $offset += 5;
                $type = $buffer[$offset];
            } elseif ('1' === $type && self::PARSE_BIND_COMPLETE === substr($buffer, $offset, 10)) {
                $offset += 10;
                if (null !== $headers) {
                    continue;
                }
                $payload = '';

                break;
            }
            $length =
                (
                    $this->nativeLengths
                        ? \Binary\read_uint32_be($buffer, $offset + 1)
                        : unpack('N', $buffer, $offset + 1)[1]
                ) - 4;
            if ($length < 0 || $length > 1_073_741_823) {
                $this->fail('Invalid PostgreSQL frame length.');
            }
            $offset += 5;
            if (($offset + $length) > strlen($buffer)) {
                $buffer = $this->fill($buffer, $offset, $length);
                $offset = 0;
            }
            $payload = substr($buffer, $offset, $length);
            $offset += $length;
            if (null === $result || 'D' !== $type) {
                break;
            }
            $result->rows[] = $payload;
        }

        if (
            'C' === $type
            && null !== $result
            && ($offset + 6) === strlen($buffer)
            && self::READY_HEADER === substr($buffer, $offset, 5)
        ) {
            $result->command = rtrim($payload, "\0");
            $type = 'Z';
            $payload = $buffer[$offset + 5];
            $offset += 6;
        }
        if ($offset === strlen($buffer)) {
            $this->buffer = '';
            $this->offset = 0;
        } else {
            $this->buffer = $buffer;
            $this->offset = $offset;
        }
        $this->type = $type;

        return $payload;
    }

    private function fill(string $buffer, int $offset, int $minimum): string
    {
        $buffer = $offset === strlen($buffer) ? '' : substr($buffer, $offset);
        do {
            $chunk = fread($this->socket, 8192);
            if (false === $chunk || '' === $chunk) {
                $this->fail('PostgreSQL connection lost or read timed out.');
            }
            $buffer .= $chunk;
        } while (strlen($buffer) < $minimum);

        return $buffer;
    }
}
