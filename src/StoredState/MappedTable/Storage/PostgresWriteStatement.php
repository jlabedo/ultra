<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Statement;

/**
 * @internal Reuse the last prepared single-row write within a run of statements.
 * Repeated keys still execute in order, with fresh parameters on each execution.
 */
final class PostgresWriteStatement
{
    private ?Statement $statement = null;
    private ?string $sql = null;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * @param list<mixed> $params
     * @return int|numeric-string
     */
    public function executeStatement(string $sql, array $params): int|string
    {
        if (null === $this->statement || $sql !== $this->sql) {
            $this->statement = $this->connection->prepare($sql);
            $this->sql = $sql;
        }

        foreach ($params as $offset => $value) {
            $this->statement->bindValue($offset + 1, $value);
        }

        return $this->statement->executeStatement();
    }
}
