<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Throwable;

/** @internal Keep at most one idle transport per configuration in this PHP process. */
final class PersistentSessions
{
    /** @var array<string, array{Wire, int, array<string, string>}> */
    private static array $idle = [];

    private readonly string $key;
    private readonly int|false $process;

    /** @param array<string, string> $config */
    public function __construct(
        #[\SensitiveParameter]
        array $config,
        string $user,
        #[\SensitiveParameter]
        string $password,
        int $timeout,
    ) {
        unset($config['user'], $config['password'], $config['connect_timeout'], $config['persistent']);
        ksort($config);
        $this->process = getmypid();
        $this->key = hash('sha256', serialize([$this->process, $config, $user, $password, $timeout]));
    }

    /** @return array{Wire, int, array<string, string>}|null */
    public function take(): ?array
    {
        $idle = self::$idle[$this->key] ?? null;
        if (null === $idle) {
            return null;
        }
        unset(self::$idle[$this->key]);

        // After DISCARD ALL the socket should be quiet. EOF or an unsolicited
        // server message (e.g. termination) makes the cached transport suspect.
        try {
            $discard = $idle[0]->readable(0);
        } catch (Throwable) {
            $discard = true;
        }
        if ($discard) {
            $idle[0]->close();

            return null;
        }

        return $idle;
    }

    public function available(): bool
    {
        return false !== $this->process && $this->process === getmypid() && !isset(self::$idle[$this->key]);
    }

    /** @param array<string, string> $parameters */
    public function store(Wire $wire, int $pid, array $parameters): void
    {
        self::$idle[$this->key] = [$wire, $pid, $parameters];
    }

    public static function clear(): void
    {
        foreach (self::$idle as [$wire]) {
            $wire->close();
        }
        self::$idle = [];
    }
}
