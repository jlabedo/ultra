<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Mapper\GeneratedNormalizerName;
use Ultra\Mapper\RuntimeNormalizerInterface;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Compiler\NormalizerGenerator;

/** @phpstan-import-type TypeOptions from UltraNormalizer */
final readonly class MapperCompilerPass implements CompilerPassInterface
{
    public const string ALLOW_RUNTIME_GENERATION_PARAMETER = 'ultra.mapper.allow_runtime_generation';
    public const string AS_VALUE_PARAMETER = 'ultra.mapper.as_value';
    public const string DEFAULT_CONTEXT_PARAMETER = 'ultra.mapper.default_context';

    public function __construct(
        private string $outputDir,
        private string $generationNamespace = GeneratedNormalizerName::DEFAULT_NAMESPACE,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        [$classes, $typeOptions] = $this->collectTaggedClasses($container);
        $container->setParameter(self::AS_VALUE_PARAMETER, $typeOptions['as_value'] ?? []);

        if ($container->hasDefinition(UltraNormalizer::class)) {
            $normalizer = $container->getDefinition(UltraNormalizer::class);
            if ([] !== $typeOptions) {
                $normalizer->setArgument('$typeOptions', $typeOptions);
            }

            foreach ([
                self::ALLOW_RUNTIME_GENERATION_PARAMETER => '$allowRuntimeGeneration',
                self::DEFAULT_CONTEXT_PARAMETER => '$defaultContext',
            ] as $parameter => $argument) {
                if (!$container->hasParameter($parameter)) {
                    continue;
                }
                $normalizer->setArgument($argument, $container->getParameter($parameter));
            }
        }

        $runtimeTypes = $this->collectRuntimeNormalizedTypes($container);

        $supportedTypes = array_fill_keys($classes, true) + $runtimeTypes;
        foreach ([UltraSerializerAdapter::class, MapperValueResolver::class] as $service) {
            if (!$container->hasDefinition($service)) {
                continue;
            }
            $container->getDefinition($service)->setArgument(1, $supportedTypes);
        }

        $this->generateNormalizers($classes, $runtimeTypes, $typeOptions);
    }

    /**
     * @return array{list<class-string>, TypeOptions}
     */
    private function collectTaggedClasses(ContainerBuilder $container): array
    {
        $classes = [];
        $options = [];

        /** @var array<string, list<array<string, mixed>>> $resources */
        $resources = $container->findTaggedResourceIds(TagNames::NORMALIZABLE);
        foreach ($resources as $id => $tags) {
            foreach ($tags as $tag) {
                $class = $container
                    ->getParameterBag()
                    ->resolveValue($tag['class'] ?? $container->findDefinition($id)->getClass());
                if (!is_string($class)) {
                    throw new \LogicException(sprintf(
                        'Service "%s" tagged "%s" has no class; use tag attribute "class" to specify one.',
                        $id,
                        TagNames::NORMALIZABLE,
                    ));
                }
                if (!class_exists($class)) {
                    throw new \RuntimeException(sprintf(
                        'Cannot compile mapper normalizer for missing class "%s".',
                        $class,
                    ));
                }
                $classes[$class] = true;
                foreach (['as_value', 'collect_denormalization_errors'] as $option) {
                    if (!array_key_exists($option, $tag)) {
                        continue;
                    }
                    $value = $container->getParameterBag()->resolveValue($tag[$option]);
                    if (!is_bool($value)) {
                        throw new \LogicException(sprintf(
                            'Mapper option "%s" for "%s" must be a boolean.',
                            $option,
                            $class,
                        ));
                    }
                    if (isset($options[$option][$class]) && $options[$option][$class] !== $value) {
                        throw new \LogicException(sprintf('Conflicting Mapper option "%s" for "%s".', $option, $class));
                    }
                    $options[$option][$class] = $value;
                }
            }
        }

        ksort($classes);

        return [array_keys($classes), $options];
    }

    /**
     * @return array<class-string, true>
     */
    private function collectRuntimeNormalizedTypes(ContainerBuilder $container): array
    {
        $types = [];

        foreach ($container->findTaggedServiceIds(TagNames::RUNTIME_NORMALIZER) as $id => $tags) {
            $definition = $container->findDefinition($id);
            $class = $definition->getClass();
            if (null === $class) {
                throw new \LogicException(sprintf(
                    'Service "%s" tagged "%s" has no class.',
                    $id,
                    TagNames::RUNTIME_NORMALIZER,
                ));
            }
            $class = $container->getParameterBag()->resolveValue($class);
            if (!is_string($class) || !class_exists($class) || !is_a($class, RuntimeNormalizerInterface::class, true)) {
                throw new \LogicException(sprintf(
                    'Service "%s" tagged "%s" must implement %s.',
                    $id,
                    TagNames::RUNTIME_NORMALIZER,
                    RuntimeNormalizerInterface::class,
                ));
            }
            if ($container->hasDefinition(UltraNormalizer::class)) {
                $container->getDefinition(
                    UltraNormalizer::class,
                )->addMethodCall('registerRuntimeNormalizer', [new Reference($id)]);
            }

            // @mago-expect analyser:possibly-static-access-on-interface
            foreach ($class::handledTypes() as $type) {
                $types[$type] = true;
            }
        }

        ksort($types);

        return $types;
    }

    /**
     * @param list<class-string> $classes
     * @param TypeOptions $typeOptions
     * @param array<class-string, true> $runtimeNormalizedTypes
     */
    private function generateNormalizers(array $classes, array $runtimeNormalizedTypes, array $typeOptions): void
    {
        if ([] === $classes) {
            return;
        }

        if (!class_exists(NormalizerGenerator::class)) {
            throw new \RuntimeException(
                'Cannot compile mapper normalizers because ultra/mapper-compiler is not installed.',
            );
        }

        if (!is_dir($this->outputDir)) {
            mkdir($this->outputDir, 0o777, true);
        }

        foreach ($classes as $className) {
            $normalizerClass = GeneratedNormalizerName::forType($className, $this->generationNamespace);
            $cacheFile = rtrim($this->outputDir, '/') . '/' . GeneratedNormalizerName::cacheFileName($normalizerClass);
            $fileGen = NormalizerGenerator::for($className, $normalizerClass, $runtimeNormalizedTypes, $typeOptions);

            file_put_contents($cacheFile, $fileGen->generate());
        }
    }
}
