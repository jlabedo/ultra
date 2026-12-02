<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Symfony;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\QueryGuardDefinition;

final readonly class MappedTableExtension implements ContainerExtension
{
    /**
     * @param list<QueryGuardDefinition> $queryGuards
     * @param array<array-key, string|array{table?: string, singleWriter?: bool}> $rowSets Table IDs, optionally keyed by service ID.
     */
    public function __construct(
        private array $queryGuards = [],
        private array $rowSets = [],
        private string $unitOfWork = MappedTableUnitOfWork::class,
    ) {}

    public function build(ContainerBuilder $container): void
    {
        $configured = [];
        if ($container->hasParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS)) {
            /** @var list<QueryGuardDefinition> $configured */
            $configured = $container->getParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS);
        } else {
            $container->addCompilerPass(new MappedRowSetCompilerPass(), priority: -5);
            $container->addCompilerPass(new MappedQueryGuardCompilerPass(), priority: -30);
        }
        $container->setParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS, [
            ...$configured,
            ...$this->queryGuards,
        ]);

        /** @var list<array{id: string, table: string, coordinator: string, singleWriter: bool}> $selections */
        $selections = $container->hasParameter(MappedRowSetCompilerPass::ROW_SETS)
            ? $container->getParameter(MappedRowSetCompilerPass::ROW_SETS)
            : [];
        foreach ($this->rowSets as $id => $source) {
            if (
                is_array($source)
                && (is_int($id) || [] !== array_diff_key($source, ['table' => true, 'singleWriter' => true]))
            ) {
                throw new \InvalidArgumentException(
                    'Mapped row set options need a service ID and accept table and singleWriter.',
                );
            }
            $table = is_string($source) ? $source : $source['table'] ?? (string) $id;
            $selections[] = [
                'id' => is_int($id) ? $table : $id,
                'table' => $table,
                'coordinator' => $this->unitOfWork,
                'singleWriter' => is_array($source) && ($source['singleWriter'] ?? false),
            ];
        }
        $container->setParameter(MappedRowSetCompilerPass::ROW_SETS, $selections);
    }
}
