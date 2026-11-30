<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\Mapper\Attribute\AsValue;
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

        $container
            ->registerForAutoconfiguration(RuntimeNormalizerInterface::class)
            ->addTag(TagNames::RUNTIME_NORMALIZER);

        $container->registerAttributeForAutoconfiguration(AsValue::class, static function (
            ChildDefinition $definition,
            AsValue $attribute,
            \ReflectionClass $reflector,
        ): void {
            $definition->addResourceTag(TagNames::NORMALIZABLE, ['class' => $reflector->getName()]);
        });

        $buildDir = $container->getParameter('kernel.build_dir');
        assert(is_string($buildDir), 'The kernel build directory must be a string.');

        $container->addCompilerPass(new MapperCompilerPass($buildDir . '/mapper', $this->generationNamespace));
    }
}
