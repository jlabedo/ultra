<?php

declare(strict_types=1);

namespace Ultra\Sql;

use Ultra\Sql\Internal\Template;

/** A snapshot ready for query($sql, $params) or execute($sql, $params). */
final readonly class Fragment implements FragmentBuilder
{
    public string $sql;

    /**
     * @internal Use sql() or expr() to check markers and bind values.
     * @param list<scalar|null> $params
     */
    public function __construct(
        private string $source,
        public array $params = [],
    ) {
        $this->sql = [] === $params && str_contains($source, '??') ? Template::unescape($source) : $source;
    }

    /** @internal An enclosing query may introduce parameters even when this fragment has none. */
    public function parameterized(): string
    {
        return $this->source;
    }

    public function build(): self
    {
        return $this;
    }
}
