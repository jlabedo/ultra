<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Ultra\Container\ContainerExtension;
use Ultra\Mapper\Attribute\AsValue;
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;
use Ultra\Mapper\Attribute\Normalizable;
use Ultra\Mapper\GeneratedNormalizerName;
use Ultra\Mapper\RuntimeNormalizerInterface;
use Ultra\Mapper\UltraNormalizer;

final class MapperExtension implements ContainerExtension
{
    /** @param array<array-key, mixed> $defaultContext */
    public function __construct(
        private readonly string $generationNamespace = GeneratedNormalizerName::DEFAULT_NAMESPACE,
        private readonly bool $allowRuntimeGeneration = true,
        private readonly array $defaultContext = [],
    ) {}

    public function build(ContainerBuilder $container): void
    {
        $container
            ->register(UltraNormalizer::class, UltraNormalizer::class)
            ->setArguments([
                '%kernel.build_dir%/mapper',
                $this->generationNamespace,
                '$allowRuntimeGeneration' => $this->allowRuntimeGeneration,
                '$defaultContext' => $this->defaultContext,
            ]);

        if (interface_exists(ValueResolverInterface::class)) {
            // Run before HttpKernel collects the named resolvers.
            $container->addCompilerPass(new MapperValueResolverPass(), priority: 1);
            $container
                ->register(MapperValueResolver::class, MapperValueResolver::class)
                ->setArguments([
                    new Reference(UltraNormalizer::class),
                    [],
                    new Reference('validator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ])
                ->addTag('controller.targeted_value_resolver', ['name' => MapperValueResolver::class]);
        }

        if (interface_exists(NormalizerInterface::class)) {
            $container
                ->register(UltraSerializerAdapter::class, UltraSerializerAdapter::class)
                ->setArguments([new Reference(UltraNormalizer::class), []])
                ->addTag('serializer.normalizer', ['priority' => 100]);
        }

        $container
            ->registerForAutoconfiguration(RuntimeNormalizerInterface::class)
            ->addTag(TagNames::RUNTIME_NORMALIZER);

        $registerNormalizable = static function (
            ChildDefinition $definition,
            AsValue|CollectDenormalizationErrors|Normalizable $attribute,
            \ReflectionClass $reflector,
        ): void {
            $definition->addResourceTag(TagNames::NORMALIZABLE, ['class' => $reflector->getName()]);
        };
        $container->registerAttributeForAutoconfiguration(AsValue::class, $registerNormalizable);
        $container->registerAttributeForAutoconfiguration(CollectDenormalizationErrors::class, $registerNormalizable);
        $container->registerAttributeForAutoconfiguration(Normalizable::class, $registerNormalizable);

        $buildDir = $container->getParameter('kernel.build_dir');
        assert(is_string($buildDir), 'The kernel build directory must be a string.');

        $container->addCompilerPass(new MapperCompilerPass($buildDir . '/mapper', $this->generationNamespace));
    }
}
