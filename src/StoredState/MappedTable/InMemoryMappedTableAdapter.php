<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Storage\InMemoryRowSetStorage;

final class InMemoryMappedTableAdapter extends MappedTableAdapter
{
    public function __construct(
        private readonly InMemoryRowDatabase $database,
    ) {}

    public function assertActiveTransaction(): void
    {
        if (!$this->database->isTransactionActive()) {
            throw new \LogicException('Mapped table flush requires an active transaction.');
        }
    }

    public function acquireGuardLock(string $namespace, string $key, GuardLockMode $mode): void {}

    public function createDefined(MappedRowSetMetadata $mapping): BatchedRowSet|OptimisticRowSet
    {
        return $this->bind($mapping, new InMemoryRowSetStorage($this->database, $mapping));
    }
}
