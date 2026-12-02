<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Symfony;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\MappedTable\Attribute\MapTable;
use Ultra\MappedTable\QueryGuardDefinition;

final readonly class MappedTableExtension implements ContainerExtension
{
    /** @param list<QueryGuardDefinition> $queryGuards */
    public function __construct(
        private array $queryGuards = [],
    ) {}

    public function build(ContainerBuilder $container): void
    {
        $configured = [];
        if ($container->hasParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS)) {
            /** @var list<QueryGuardDefinition> $configured */
            $configured = $container->getParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS);
        } else {
            $container->registerAttributeForAutoconfiguration(MapTable::class, static function (
                ChildDefinition $definition,
                MapTable $attribute,
                \ReflectionClass|\ReflectionMethod $reflector,
            ): void {
                $definition->addTag(MappedRowSetCompilerPass::TABLE_TAG, [
                    'id' => $attribute->serviceId ?? $attribute->table,
                    'table' => $attribute->table,
                    'coordinator' => $attribute->unitOfWork,
                    'singleWriter' => $attribute->singleWriter,
                ]);
            });
            $container->addCompilerPass(new MappedRowSetCompilerPass(), priority: -5);
            $container->addCompilerPass(new MappedQueryGuardCompilerPass(), priority: -30);
        }
        $container->setParameter(MappedQueryGuardCompilerPass::CONFIGURED_GUARDS, [
            ...$configured,
            ...$this->queryGuards,
        ]);
    }
}
