<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Psr\Container\ContainerInterface;
use Ultra\MappedTable\Exception\UnknownRowSetException;

/** Exposes manually assembled row sets by Schema table ID. */
final readonly class InMemoryRowSetContainer implements ContainerInterface
{
    /** @param array<string, BatchedRowSet|OptimisticRowSet> $rowSets */
    public function __construct(
        private array $rowSets,
    ) {}

    public function has(string $id): bool
    {
        return isset($this->rowSets[$id]);
    }

    public function get(string $id): BatchedRowSet|OptimisticRowSet
    {
        return $this->rowSets[$id] ?? throw new UnknownRowSetException($id);
    }
}
