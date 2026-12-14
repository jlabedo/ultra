<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;
use Ultra\Mapper\Path;
use Ultra\Mapper\UltraNormalizer;

/**
 * Generates high-performance normalizer classes for objects and value objects.
 *
 * @phpstan-import-type TypeOptions from UltraNormalizer
 */
class NormalizerGenerator
{
    /**
     * @param class-string $originClassname
     * @param array<class-string, true> $availableRuntimeNormalizer
     * @param TypeOptions $typeOptions
     */
    public static function for(
        string $originClassname,
        string $normalizerClass,
        array $availableRuntimeNormalizer,
        array $typeOptions = [],
    ): GeneratedNormalizerFile {
        $registry = new CodeGeneratorBuilderRegistry($availableRuntimeNormalizer, $typeOptions['as_value'] ?? []);
        $codeGen = $registry->getCodeGenerator(
            Type::object($originClassname),
            CodeGeneratorContext::new(inline: true, typeCheck: true),
        );

        $classToAutoload = self::sharesSourceFileWithMappedType($originClassname, $registry->getObjectTypes())
            ? $originClassname
            : null;

        $collectErrors =
            $typeOptions['collect_denormalization_errors'][$originClassname]
            ?? [] !== new \ReflectionClass($originClassname)->getAttributes(CollectDenormalizationErrors::class);

        return self::generate($codeGen, $normalizerClass, $classToAutoload, $collectErrors);
    }

    /**
     * Generate a normalizer class for the given target class.
     *
     * @param string $normalizerClass The FQCN of the generated normalizer
     * @param class-string|null $classToAutoload
     */
    private static function generate(
        CodeGenerator $codeGen,
        string $normalizerClass,
        ?string $classToAutoload,
        bool $collectErrors,
    ): GeneratedNormalizerFile {
        $toScalarBody = self::encloseInReturnStatement($codeGen->generateNormalization('$value'));
        $fromScalarBody = $codeGen->generateDenormalization(
            '$value',
            $bodyBuilder = new MethodBodyBuilder(collectErrors: $collectErrors),
            Path::new(),
        );
        $bodyBuilder->setReturn($fromScalarBody);

        return new GeneratedNormalizerFile($normalizerClass, $toScalarBody, $bodyBuilder->getCode(), $classToAutoload);
    }

    /**
     * @param class-string $className
     * @param list<class-string> $mappedTypes
     */
    private static function sharesSourceFileWithMappedType(string $className, array $mappedTypes): bool
    {
        if (count($mappedTypes) < 2 || !class_exists($className, false)) {
            return false;
        }
        $class = new \ReflectionClass($className);
        $sourceFile = $class->getFileName();
        if (false === $sourceFile) {
            return false;
        }

        foreach ($mappedTypes as $mappedType) {
            if ($mappedType === $className || !class_exists($mappedType, false)) {
                continue;
            }
            $mappedClass = new \ReflectionClass($mappedType);
            if ($sourceFile === $mappedClass->getFileName() && $class->getName() !== $mappedClass->getName()) {
                return true;
            }
        }

        return false;
    }

    private static function encloseInReturnStatement(string $code): string
    {
        return "return {$code};";
    }
}
