<?php

declare(strict_types=1);

namespace Ultra\StateStore;

/** @internal Shared for one compilation, before Mapper shapes and SQL types are needed. */
final class StateDeclarations
{
    /** @var array<class-string, StateDeclaration> */
    private array $states = [];

    /** @var array<string, list<string>>|null */
    private ?array $tableScopes = null;

    /** @var array<class-string, array<string, string>> */
    private array $scopes = [];

    /** @param (\Closure(): array<string, list<string>>)|null $readTableScopes */
    public function __construct(
        private readonly ?\Closure $readTableScopes = null,
    ) {}

    /** @param class-string $class */
    public function get(string $class): StateDeclaration
    {
        return $this->states[$class] ??= StateDeclaration::read($class);
    }

    /**
     * Only roots bind scope properties. Collection items inherit their owner's scope.
     *
     * @param class-string $class
     * @param list<string>|null $mappedColumns Canonical scope from the compiled table, when available.
     * @return array<string, string>
     */
    public function scopeFor(string $class, ?array $mappedColumns = null): array
    {
        $state = $this->get($class);
        if (!isset($this->scopes[$class])) {
            $columns = $mappedColumns ?? $this->declaredScope($state->tableId);

            return $this->scopes[$class] = StateDeclaration::resolveScope($class, $state->propertyColumns, $columns);
        }

        // Routing may have bound this state before the physical mapping was compiled.
        if (null !== $mappedColumns) {
            $columns = array_values($this->scopes[$class]);
            sort($columns, SORT_STRING);
            if ($columns !== $mappedColumns) {
                throw new \LogicException(sprintf('Scope of table "%s" changed during compilation.', $state->tableId));
            }
        }

        return $this->scopes[$class];
    }

    /** @return list<string> */
    private function declaredScope(string $tableId): array
    {
        $this->tableScopes ??= null === $this->readTableScopes ? [] : ($this->readTableScopes)();

        return $this->tableScopes[$tableId] ?? [];
    }
}
