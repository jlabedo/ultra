<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use Closure;
use InvalidArgumentException;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Internal\Connection as BaseConnection;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\TransactionManager;

final class Connection extends BaseConnection
{
    public const int DEFAULT_PIPELINE_SIZE = 64;

    /**
     * A borrowed session must resolve the owner's current client and use its transaction manager.
     * @param Client|(Closure(): Client) $client
     */
    public function __construct(
        private readonly Client|Closure $client,
        int $pipelineSize = self::DEFAULT_PIPELINE_SIZE,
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
        parent::__construct($transactions, new Pipeline($client, $pipelineSize));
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

    private function write(string $sql): void
    {
        try {
            $this->client()->exec($sql);
        } catch (PostgresException $error) {
            throw self::failure($error, $sql, []);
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
}
