<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use InvalidArgumentException;
use Throwable;
use Ultra\Dbal\Connection as Contract;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Internal\Atomic;
use Ultra\Dbal\Internal\Completed;
use Ultra\Dbal\Internal\PipelineTransactions;
use Ultra\Dbal\Sql;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\Internal\PipelineGroup;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;

final class Connection implements Contract
{
    public const int DEFAULT_PIPELINE_SIZE = 64;

    private readonly DbalTransactionManager|PipelineTransactions $transactions;
    private ?Pipeline $pipeline = null;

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
        $this->transactions = $transactions instanceof DbalTransactionManager
            ? $transactions
            : new PipelineTransactions($transactions);
    }

    public ?Throwable $pipelineError {
        get => $this->pipeline?->error;
    }

    public function synchronize(): void
    {
        $this->pipeline?->synchronize();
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
        return Atomic::run($this->transactions, $work, $this->write(...));
    }

    public function query(string $sql, array $params = []): Future
    {
        if (null !== $this->pipeline) {
            return $this->pipeline->query($sql, $params);
        }
        try {
            return new Completed(new Result($this->client()->query($sql, Sql::parameters($params))));
        } catch (PostgresException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): Future
    {
        if (null !== $this->pipeline) {
            return $this->pipeline->execute($sql, $params);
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

    public function pipeline(callable $work): mixed
    {
        if (null !== $this->pipeline) {
            $this->pipeline->assertAvailable();
            return $work();
        }
        $client = $this->client();

        return $client->withPipeline(function (PipelineGroup $group) use ($client, $work) {
            $pipeline = new Pipeline($client, $group, $this->pipelineSize);
            $this->pipeline = $pipeline;
            try {
                return $this->transactions->withTransactionControl(
                    $pipeline->control(...),
                    static fn() => $pipeline->run($work),
                );
            } finally {
                $this->pipeline = null;
            }
        });
    }
}
