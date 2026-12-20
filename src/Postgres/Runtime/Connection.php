<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use Ultra\Postgres\Internal\AbstractSession;
use Ultra\Postgres\Internal\Client;
use Ultra\Postgres\Internal\NativePipeline;

/** @extends AbstractSession<Result> */
final class Connection extends AbstractSession
{
    public const int DEFAULT_PIPELINE_SIZE = 32;
    public const int ATTR_PERSISTENT = Client::ATTR_PERSISTENT;
    public const int ATTR_TIMEOUT = Client::ATTR_TIMEOUT;

    private readonly Client $client;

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
        int $pipelineSize = self::DEFAULT_PIPELINE_SIZE,
    ) {
        $this->client = new Client($dsn, $username, $password, $options);
        parent::__construct($this->client, new NativePipeline($this->client, $pipelineSize));
    }

    private function __clone() {}

    public function synchronize(): void
    {
        parent::synchronize();
        $this->client->confirmBegin();
    }

    protected function createSavepoint(string $name): void
    {
        $this->client->exec("SAVEPOINT {$name}");
    }

    protected function rollbackSavepoint(string $name): void
    {
        $this->client->exec("ROLLBACK TO SAVEPOINT {$name}");
    }

    protected function releaseSavepoint(string $name): void
    {
        $this->client->exec("RELEASE SAVEPOINT {$name}");
    }

    public function prepare(string $sql, bool $named = true): Statement
    {
        $this->synchronize();
        return $this->client->prepare($sql, $named);
    }

    /** @param iterable<string> $chunks */
    public function copyFrom(string $sql, iterable $chunks): int
    {
        $this->synchronize();
        return $this->client->copyFrom($sql, $chunks);
    }

    /** @param callable(string): void $consume */
    public function copyTo(string $sql, callable $consume): int
    {
        $this->synchronize();
        return $this->client->copyTo($sql, $consume);
    }

    public function quote(string $value, int $type = Statement::PARAM_STR): string
    {
        return $this->client->quote($value, $type);
    }

    public function escapeIdentifier(string $identifier): string
    {
        return $this->client->escapeIdentifier($identifier);
    }

    public function getPid(): int
    {
        return $this->client->getPid();
    }

    public function parameterStatus(string $name): ?string
    {
        return $this->client->parameterStatus($name);
    }

    /** @return array{message: string, pid: int, payload: string}|false */
    public function getNotify(int $timeoutMilliseconds = 0): array|false
    {
        $this->synchronize();
        return $this->client->getNotify($timeoutMilliseconds);
    }

    /** @param (callable(string): void)|null $callback */
    public function setNoticeCallback(?callable $callback): void
    {
        $this->synchronize();
        $this->client->setNoticeCallback($callback);
    }

    public function lastInsertId(?string $name = null): string
    {
        $this->synchronize();
        return $this->client->lastInsertId($name);
    }

    public function lobCreate(): int
    {
        $this->synchronize();
        return $this->client->lobCreate();
    }

    public function lobWrite(int $oid, string $data, int $offset = 0): void
    {
        $this->synchronize();
        $this->client->lobWrite($oid, $data, $offset);
    }

    public function lobRead(int $oid, int $offset, int $length): string
    {
        $this->synchronize();
        return $this->client->lobRead($oid, $offset, $length);
    }

    public function lobUnlink(int $oid): bool
    {
        $this->synchronize();
        return $this->client->lobUnlink($oid);
    }

    public function close(): void
    {
        $this->synchronize();
        $this->client->close();
    }

    /** Close idle connections only. Active clients keep exclusive ownership of their sessions. */
    public static function clearPersistentConnections(): void
    {
        Client::clearPersistentConnections();
    }
}
