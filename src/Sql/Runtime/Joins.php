<?php

declare(strict_types=1);

namespace Ultra\Sql;

use InvalidArgumentException;

final class Joins implements FragmentBuilder
{
    /** @var array<array-key, Fragment> */
    private array $definitions = [];

    /** @var array<array-key, true> */
    private array $required = [];

    /** @var list<Fragment> */
    private array $joins = [];

    public function add(string|Fragment $join): self
    {
        $this->joins[] = is_string($join) ? sql($join) : $join;
        return $this;
    }

    public function define(string $name, string|Fragment $join): self
    {
        if (isset($this->definitions[$name])) {
            throw new InvalidArgumentException("Duplicate join: {$name}");
        }
        $this->definitions[$name] = is_string($join) ? sql($join) : $join;
        return $this;
    }

    /** Include each named join once, in order of first request. */
    public function require(string $name): self
    {
        if (!isset($this->required[$name])) {
            $this->joins[] = $this->definitions[$name] ?? throw new InvalidArgumentException("Unknown join: {$name}");
            $this->required[$name] = true;
        }
        return $this;
    }

    public function build(): Fragment
    {
        return namespace\join("\n", ...$this->joins);
    }
}
