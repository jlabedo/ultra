<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use function count;
use function strrpos;
use function substr;

/** @internal Retain wire rows until requested, without allocating PHP values for unread results. */
final class RowSet
{
    /** @var list<string> */
    public array $rows = [];
    public string $command = '';
    public ?self $next = null;

    public function __construct(
        public readonly Columns $columns = new Columns(),
    ) {}

    public function rowCount(): int
    {
        if ([] !== $this->rows) {
            return count($this->rows);
        }
        $space = strrpos($this->command, ' ');

        return false === $space ? 0 : (int) substr($this->command, $space + 1);
    }
}
