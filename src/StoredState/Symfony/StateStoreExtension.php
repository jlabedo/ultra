<?php

declare(strict_types=1);

namespace Ultra\StateStore_Bundle;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Container\ContainerExtension;
use Ultra\MappedTable\Symfony\MappedRowSetCompilerPass;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Bundle\TagNames as MapperTagNames;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\StateDeclarations;
use Ultra\StateStore\StateMetadataRegistry;
use Ultra\StateStore\StateRowSets;
use Ultra\StateStore\StateStore;
use Ultra\StateStore_Bundle\DependencyInjection\Compiler\StateStoreCompilerPass;

final class StateStoreExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(State::class, static function (
            ChildDefinition $definition,
            State $attribute,
            \ReflectionClass $reflector,
        ): void {
            $definition->addResourceTag(TagNames::STATE, ['class' => $reflector->getName()]);
            $definition->addResourceTag(MapperTagNames::NORMALIZABLE, ['class' => $reflector->getName()]);
        });

        $container
            ->register(StateStore::class)
            ->setArguments([
                new Reference(StateMetadataRegistry::class),
                new Reference(StateRowSets::class),
                new Reference(UltraNormalizer::class),
            ]);

        // Read activations only after attribute autoconfiguration, whichever compiler asks first.
        $declarations = new StateDeclarations(static function () use ($container): array {
            $scopes = [];
            foreach (MappedRowSetCompilerPass::configured($container) as $table) {
                $scopes[$table['table']] = $table['scope'] ?? [];
            }

            return $scopes;
        });
        $container->set(StateDeclarations::class, $declarations);
        $container->addCompilerPass(new StateStoreCompilerPass(), priority: -10);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->set(StateDeclarations::class, null);
            }
        }, PassConfig::TYPE_OPTIMIZE);
    }
}
