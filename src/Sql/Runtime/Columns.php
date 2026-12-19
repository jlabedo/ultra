<?php

declare(strict_types=1);

namespace Ultra\Sql;

final class Columns implements FragmentBuilder
{
    /** @var list<Fragment> */
    private array $columns = [];

    public function add(string|Fragment ...$columns): self
    {
        foreach ($columns as $column) {
            $this->columns[] = is_string($column) ? sql($column) : $column;
        }
        return $this;
    }

    public function build(): Fragment
    {
        return namespace\join(', ', ...$this->columns);
    }
}
