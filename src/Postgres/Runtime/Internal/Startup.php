<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use InvalidArgumentException;
use Ultra\Postgres\PostgresException;

/** @internal */
final class Startup
{
    /** @return array<string, string> */
    public static function options(#[\SensitiveParameter] string $dsn): array
    {
        if (str_starts_with($dsn, 'pgsql:') && !str_starts_with($dsn, 'pgsql://')) {
            $options = [];
            foreach (explode(';', substr($dsn, 6)) as $pair) {
                if ('' === trim($pair)) {
                    continue;
                }
                if (!str_contains($pair, '=')) {
                    throw new InvalidArgumentException('Malformed PostgreSQL DSN.');
                }
                [$name, $value] = explode('=', $pair, 2);
                $options[trim($name)] = $value;
            }

            return $options;
        }

        $parts = parse_url($dsn);
        if (
            false === $parts
            || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql', 'pgsql', 'pdo-pgsql', 'ultra-pgsql'], true)
        ) {
            throw new InvalidArgumentException('Expected a pgsql: DSN or PostgreSQL URL.');
        }

        $options = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            if (!str_contains($pair, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2);
            $options[urldecode($name)] = urldecode($value);
        }
        foreach (['user' => 'user', 'pass' => 'password', 'host' => 'host', 'port' => 'port'] as $key => $name) {
            if (!isset($parts[$key])) {
                continue;
            }
            $options[$name] = rawurldecode((string) $parts[$key]);
        }
        if (isset($parts['path'])) {
            $options['dbname'] = rawurldecode(substr($parts['path'], 1));
        }

        return $options;
    }

    /** @param array<string, string> $options */
    public static function authenticate(
        Wire $wire,
        #[\SensitiveParameter]
        array $options,
        string $user,
        #[\SensitiveParameter]
        string $password,
    ): void {
        $parameters = [
            'user' => $user,
            'database' => $options['dbname'] ?? $user,
            'client_encoding' => 'UTF8',
            'application_name' => $options['application_name'] ?? 'ultra',
            'options' => $options['options'] ?? '',
        ];
        $body = pack('N', 196_608);
        foreach ($parameters as $key => $value) {
            if (str_contains($value, "\0")) {
                throw new InvalidArgumentException('Invalid startup parameter.');
            }
            $body .= $key . "\0" . $value . "\0";
        }
        $wire->write(pack('N', strlen($body) + 5) . $body . "\0");

        $payload = $wire->read();
        $type = $wire->type;
        if ('R' === $type && 10 === unpack('N', $payload)[1]) {
            if (!in_array('SCRAM-SHA-256', explode("\0", substr($payload, 4)), true)) {
                $wire->fail('Server does not offer SCRAM-SHA-256.');
            }
            self::scram($wire, $password);
            $payload = $wire->read();
            $type = $wire->type;
        } elseif ('R' === $type && "\0\0\0\0" !== $payload) {
            $response = match (unpack('N', $payload)[1]) {
                3 => $password,
                5 => 'md5' . md5(md5($password . $user) . substr($payload, 4)),
                default => $wire->fail('Unsupported PostgreSQL authentication method.'),
            };
            $wire->write(Wire::frame('p', $response . "\0"));
            $payload = $wire->read();
            $type = $wire->type;
        }

        if ('E' === $type) {
            throw PostgresException::server($payload);
        }
        if ('R' !== $type || "\0\0\0\0" !== $payload) {
            $wire->fail('Expected PostgreSQL AuthenticationOk.');
        }
    }

    private static function scram(Wire $wire, #[\SensitiveParameter] string $password): void
    {
        $nonce = base64_encode(random_bytes(18));
        $first = 'n=,r=' . $nonce;
        $wire->write(Wire::frame('p', "SCRAM-SHA-256\0" . pack('N', strlen($first) + 3) . 'n,,' . $first));
        $challenge = self::sasl($wire, 11);
        $matches = [];
        if (!preg_match('/^r=([!-+\x2d-~]+),s=([A-Za-z0-9+\/=]+),i=([0-9]+)$/D', $challenge, $matches)) {
            $wire->fail('Invalid SCRAM challenge.');
        }
        $salt = base64_decode($matches[2], true);
        $iterations = (int) $matches[3];
        if (
            !str_starts_with($matches[1], $nonce)
            || $matches[1] === $nonce
            || false === $salt
            || $iterations < 1
            || $iterations > 1_000_000
        ) {
            $wire->fail('Invalid SCRAM parameters.');
        }

        $last = 'c=biws,r=' . $matches[1];
        $auth = $first . ',' . $challenge . ',' . $last;
        $salted = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $client = hash_hmac('sha256', 'Client Key', $salted, true);
        $server = hash_hmac('sha256', 'Server Key', $salted, true);
        $proof = $client ^ hash_hmac('sha256', $auth, hash('sha256', $client, true), true);
        $wire->write(Wire::frame('p', $last . ',p=' . base64_encode($proof)));
        $signature = 'v=' . base64_encode(hash_hmac('sha256', $auth, $server, true));
        if (!hash_equals($signature, self::sasl($wire, 12))) {
            $wire->fail('Invalid SCRAM server signature.');
        }
    }

    private static function sasl(Wire $wire, int $step): string
    {
        $payload = $wire->read();
        $type = $wire->type;
        if ('E' === $type) {
            throw PostgresException::server($payload);
        }
        if ('R' !== $type || !str_starts_with($payload, pack('N', $step))) {
            $wire->fail('Unexpected SCRAM authentication response.');
        }

        return substr($payload, 4);
    }
}
