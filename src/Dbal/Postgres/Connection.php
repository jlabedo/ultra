<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use InvalidArgumentException;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Internal\Completed;
use Ultra\Dbal\Internal\Connection as BaseConnection;
use Ultra\Dbal\Sql;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\Internal\PipelineGroup;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\TransactionManager;

/** @extends BaseConnection<Pipeline> */
final class Connection extends BaseConnection
{
    public const int DEFAULT_PIPELINE_SIZE = 64;

    /**
     * A borrowed session must resolve the owner's current client and use its transaction manager.
     * @param Client|(Closure(): Client) $client
     */
    public function __construct(
        private readonly Client|Closure $client,
        private readonly int $pipelineSize = self::DEFAULT_PIPELINE_SIZE,
        ?TransactionManager $transactions = null,
    ) {
        if ($pipelineSize < 1) {
            throw new InvalidArgumentException('Pipeline size must be positive.');
        }
        if (null === $transactions) {
            if (!$client instanceof Client) {
                throw new InvalidArgumentException('A borrowed session requires its transaction manager.');
            }
            $transactions = new Transactions($client);
        }
        parent::__construct($transactions);
    }

    private function client(): Client
    {
        return $this->client instanceof Client ? $this->client : ($this->client)();
    }

    protected function createSavepoint(string $name): void
    {
        $this->write("SAVEPOINT {$name}");
    }

    protected function rollbackSavepoint(string $name): void
    {
        $this->write("ROLLBACK TO SAVEPOINT {$name}");
    }

    protected function releaseSavepoint(string $name): void
    {
        $this->write("RELEASE SAVEPOINT {$name}");
    }

    public function query(string $sql, array $params = []): Future
    {
        if (null !== $this->session->pipeline) {
            return $this->session->pipeline->query($sql, $params);
        }
        try {
            return new Completed(new Result($this->client()->query($sql, Sql::parameters($params))));
        } catch (PostgresException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): Future
    {
        if (null !== $this->session->pipeline) {
            return $this->session->pipeline->execute($sql, $params);
        }
        return new Completed($this->write($sql, $params));
    }

    /** @param list<mixed> $params */
    private function write(string $sql, array $params = []): int
    {
        try {
            return $this->client()->exec($sql, Sql::parameters($params));
        } catch (PostgresException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    /**
     * @internal
     * @param list<mixed> $params
     */
    public static function failure(PostgresException $error, ?string $sql, array $params): DatabaseException
    {
        return DatabaseException::fromSqlState($error->sqlState, $sql, $params, $error, $error->fields['n'] ?? null);
    }

    protected function openPipeline(callable $work): mixed
    {
        $client = $this->client();
        return $client->withPipeline(fn(PipelineGroup $group) => $this->session->run(
            new Pipeline($client, $group, $this->pipelineSize),
            $work,
        ));
    }
}
