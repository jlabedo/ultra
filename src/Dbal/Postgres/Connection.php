<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use InvalidArgumentException;
use LogicException;
use Ultra\Dbal\Connection as Contract;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Sql;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\Internal\PipelineGroup;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\TransactionManager;

final readonly class Connection implements Contract
{
    public const int DEFAULT_PIPELINE_SIZE = 64;

    private TransactionManager $transactions;

    /**
     * A borrowed session must resolve the owner's current client and use its transaction manager.
     * @param Client|(Closure(): Client) $client
     */
    public function __construct(
        private Client|Closure $client,
        private int $pipelineSize = self::DEFAULT_PIPELINE_SIZE,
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
        $this->transactions = $transactions;
    }

    public function transactions(): TransactionManager
    {
        return $this->transactions;
    }

    private function client(): Client
    {
        return $this->client instanceof Client ? $this->client : ($this->client)();
    }

    public function atomic(callable $work): mixed
    {
        if (!$this->transactions->isTransactionActive()) {
            return $this->transactions->transactional($work);
        }

        // PostgreSQL resolves the most recent matching name. Release it on both paths
        // so an enclosing scope with the same name becomes visible again.
        $this->execute('SAVEPOINT ultra_dbal_atomic');
        try {
            $value = $work();
        } catch (\Throwable $failure) {
            $this->execute('ROLLBACK TO SAVEPOINT ultra_dbal_atomic');
            $this->execute('RELEASE SAVEPOINT ultra_dbal_atomic');
            throw $failure;
        }
        $this->execute('RELEASE SAVEPOINT ultra_dbal_atomic');
        return $value;
    }

    public function query(string $sql, array $params = []): Result
    {
        try {
            return new Result($this->client()->query($sql, Sql::parameters($params)));
        } catch (PostgresException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): int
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

    public function pipeline(callable $work): mixed
    {
        if (!$this->transactions->isTransactionActive()) {
            throw new LogicException('A pipeline requires an active transaction.');
        }
        $client = $this->client();

        return $client->withPipeline(
            fn(PipelineGroup $group) => new Pipeline($client, $group, $this->pipelineSize)->run($work),
        );
    }
}
