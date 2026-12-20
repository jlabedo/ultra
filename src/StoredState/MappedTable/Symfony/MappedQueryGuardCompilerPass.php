<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Symfony;

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MappedTable\Attribute\DefineQueryGuard;
use Ultra\MappedTable\Guard\QueryGuardRule;
use Ultra\MappedTable\Guard\QueryGuardRules;
use Ultra\MappedTable\MappedRowSetMapping;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDefinition;

/** @internal */
final class MappedQueryGuardCompilerPass implements CompilerPassInterface
{
    public const string CONFIGURED_GUARDS = 'ultra.mapped_table.compiling.configured_guards';

    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, MappedRowSetMapping> $mappings */
        $mappings = $container->getParameter(MappedRowSetCompilerPass::MAPPINGS);
        $container->getParameterBag()->remove(MappedRowSetCompilerPass::MAPPINGS);
        /** @var list<QueryGuardDefinition> $configured */
        $configured = $container->getParameter(self::CONFIGURED_GUARDS);
        $container->getParameterBag()->remove(self::CONFIGURED_GUARDS);
        $rules = QueryGuardRules::compile([...$configured, ...$this->attributeDefinitions($container)], $mappings);
        if ([] !== $mappings) {
            $this->registerQueryGuards($container, $rules);
        }
    }

    /** @return list<QueryGuardDefinition> */
    private function attributeDefinitions(ContainerBuilder $container): array
    {
        $guards = [];
        foreach ($container->getDefinitions() as $service) {
            $class = $service->getClass();
            if (null === $class || $service->isAbstract() || !$service->isAutowired()) {
                continue;
            }
            $class = $container->getParameterBag()->resolveValue($class);
            if (!is_string($class) || !class_exists($class)) {
                continue;
            }

            $reflection = $container->getReflectionClass($class, false);
            foreach ($reflection?->getConstructor()?->getParameters() ?? [] as $parameter) {
                $attribute = ($parameter->getAttributes(DefineQueryGuard::class)[0] ?? null)?->newInstance();
                if (null === $attribute) {
                    continue;
                }

                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType || QueryGuard::class !== $type->getName()) {
                    throw new \LogicException(sprintf(
                        '%s::$%s must be typed as %s to use DefineQueryGuard.',
                        $class,
                        $parameter->getName(),
                        QueryGuard::class,
                    ));
                }

                $guards[] = new QueryGuardDefinition($attribute->name, $attribute->dependencies);
                $service->setArgument(
                    '$' . $parameter->getName(),
                    new Reference(QueryGuard::class . '.' . $attribute->name),
                );
            }
        }

        return $guards;
    }

    private function registerQueryGuards(ContainerBuilder $container, QueryGuardRules $rules): void
    {
        $unitOfWork = $container->getDefinition(MappedTableUnitOfWork::class);
        $unitOfWork->addArgument(new Definition(QueryGuardRules::class, [
            array_map(
                static fn(QueryGuardRule $rule): Definition => new Definition(QueryGuardRule::class, [
                    $rule->name,
                    $rule->valueColumn,
                    $rule->valueInKey,
                    $rule->valueInOwner,
                    $rule->watchedColumns,
                ]),
                $rules->rules,
            ),
            $rules->byName,
            $rules->byRowSet,
            $rules->namespaces,
        ]));
        if ([] !== $rules->byRowSet) {
            $dependencies = [];
            foreach (array_keys($rules->byRowSet) as $id) {
                $dependencies[$id] = new Reference($id);
            }
            $unitOfWork->addArgument(new ServiceLocatorArgument($dependencies));
        }
        foreach (array_keys($rules->namespaces) as $name) {
            $container
                ->register(QueryGuard::class . '.' . $name, QueryGuard::class)
                ->setFactory([new Reference(MappedTableUnitOfWork::class), 'queryGuard'])
                ->setArguments([(string) $name]);
        }
    }
}
