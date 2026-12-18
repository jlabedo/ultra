<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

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
}
