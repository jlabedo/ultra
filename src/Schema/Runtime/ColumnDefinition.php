<?php

declare(strict_types=1);

namespace Ultra\Schema;

final readonly class ColumnDefinition
{
    public string $name;
    public SqlType $type;

    public bool $hasExplicitName;

    /**
     * @param list<string> $constraints
     */
    public function __construct(
        public string $id,
        ?string $name = null,
        ColumnType|SqlType|string|null $type = null,
        public bool $nullable = false,
        public ?string $defaultExpression = null,
        public array $constraints = [],
        ?bool $hasExplicitName = null,
        public ColumnCodec|string|null $codec = null,
        public ?int $statisticsTarget = null,
    ) {
        if (null === $type) {
            throw new \InvalidArgumentException(sprintf('Column "%s" must define a type.', $this->id));
        }

        if (null !== $statisticsTarget && ($statisticsTarget < 0 || $statisticsTarget > 10_000)) {
            throw new \InvalidArgumentException('Column statistics target must be between 0 and 10000.');
        }

        $this->type = SqlType::resolve($type);
        $this->name = $name ?? $this->id;
        $this->hasExplicitName = $hasExplicitName ?? null !== $name;
    }

    public function mappingCodec(): ColumnCodec|string
    {
        return $this->codec ?? ColumnCodec::forType($this->type);
    }

    public function equivalentTo(self $other): bool
    {
        return (
            $this->type->equivalentTo($other->type)
            && $this->nullable === $other->nullable
            && $this->defaultExpression === $other->defaultExpression
            && $this->constraints === $other->constraints
            && $this->statisticsTarget === $other->statisticsTarget
        );
    }
}
