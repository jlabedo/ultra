<?php

declare(strict_types=1);

namespace Ultra\Sql;

final class Where implements FragmentBuilder
{
    /** @var list<Fragment> */
    private array $conditions = [];

    public function and(string|Fragment $condition, string|int|float|bool|null ...$params): self
    {
        if (is_string($condition)) {
            $condition = expr($condition, ...$params);
        } elseif ([] !== $params) {
            throw new \InvalidArgumentException('A fragment already contains its parameters.');
        }
        $this->conditions[] = $condition;
        return $this;
    }

    public function build(): Fragment
    {
        return where(...$this->conditions);
    }
}
