<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Ultra\CodeGeneration\PhpCode;
use Ultra\Mapper\Exception\UnsupportedMappingDirectionException;
use Ultra\Mapper\MappingDirections;
use Ultra\Mapper\Path;

/**
 * Generates high-performance normalizer classes for objects and value objects.
 */
class NormalizerGenerator
{
    /**
     * @param class-string $originClassname
     * @param array<class-string, true> $availableRuntimeNormalizer
     */
    public static function for(
        string $originClassname,
        string $normalizerClass,
        array $availableRuntimeNormalizer,
        ?MappingDirections $directions = null,
    ): GeneratedNormalizerFile {
        $directions ??= new MappingDirections();
        $direction = $directions->forType($originClassname);
        $registry = new CodeGeneratorBuilderRegistry($availableRuntimeNormalizer, $directions);
        $codeGen = $registry->getCodeGenerator(
            Type::object($originClassname),
            CodeGeneratorContext::new(direction: $direction, path: $originClassname),
        );

        $classToAutoload = self::sharesSourceFileWithMappedType($originClassname, $registry->getObjectTypes())
            ? $originClassname
            : null;

        $toScalarBody = $direction->allowsNormalization()
            ? 'return ' . $codeGen->generateNormalization('$value') . ';'
            : self::unsupportedDirectionBody($originClassname, 'normalization');
        $fromScalarBody = $direction->allowsDenormalization()
            ? self::denormalizationBody($codeGen)
            : self::unsupportedDirectionBody($originClassname, 'denormalization');

        return new GeneratedNormalizerFile($normalizerClass, $toScalarBody, $fromScalarBody, $classToAutoload);
    }

    private static function denormalizationBody(CodeGenerator $codeGen): string
    {
        $bodyBuilder = new MethodBodyBuilder();
        $bodyBuilder->setReturn($codeGen->generateDenormalization('$value', $bodyBuilder, Path::new()));

        return $bodyBuilder->getCode();
    }

    /** @param class-string $class */
    private static function unsupportedDirectionBody(string $class, string $operation): string
    {
        return sprintf(
            'throw %s::forType(%s, %s);',
            PhpCode::fqcn(UnsupportedMappingDirectionException::class),
            PhpCode::classLiteral($class),
            PhpCode::exportValue($operation),
        );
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
}
