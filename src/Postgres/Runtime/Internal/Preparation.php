<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

/** @internal Server acknowledgements shared by all uses of a statement in a pipeline. */
final class Preparation
{
    // Bind can fail after ParseComplete but before the portal is described.
    public bool $parsed = false;
    public ?Columns $columns = null;
    public ?PipelineGroup $pending = null;

    public function __construct(
        public readonly string $name,
    ) {}

    /** Only named statements can omit Describe on subsequent executions. */
    public function rowSet(): ?RowSet
    {
        return null !== $this->columns && '' !== $this->name ? new RowSet($this->columns) : null;
    }

    public function parse(string $sql): string
    {
        if ('' !== $this->name && $this->parsed) {
            return '';
        }

        return Wire::frame('P', $this->name . "\0" . $sql . "\0\0\0");
    }
}
