<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Ultra\CodeGeneration\PhpCode;
use Ultra\Mapper\Path;

class ObjectCodeGenerator implements CodeGenerator
{
    /**
     * @param array<string, ObjectPropertyCodeGenerator> $properties
     */
    public function __construct(
        private array $properties,
        private \ReflectionClass $refClass,
    ) {}

    public function generateNormalization(string $objectVar): string
    {
        $lines = [];
        foreach ($this->properties as $name => $generator) {
            $lines[] = <<<PHP
                    '{$name}' => {$generator->generateNormalization($objectVar)}
                PHP;
        }

        return "[\n" . implode(",\n", $lines) . "\n]";
    }

    public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
    {
        $bodyBuilder->requireArray($dataVar, $path);
        $constructor = $this->refClass->getConstructor();

        $errors = $bodyBuilder->beginErrorCollection();
        $code = "new \\{$this->refClass->getName()}(";
        $constructorArgs = [];
        $constructorProperties = [];
        $optionalArgs = null;
        $positionalDefaults = $constructor?->isVariadic() ?? false;
        foreach ($constructor?->getParameters() ?? [] as $param) {
            $name = $param->getName();
            $hasDefault = $param->isDefaultValueAvailable();
            $property = $this->properties[$name] ?? null;
            if (null === $property) {
                if ($hasDefault) {
                    if ($positionalDefaults) {
                        $constructorArgs[] = $this->generateDefaultArgument($name);
                    }
                    continue;
                }
                if (!$param->allowsNull()) {
                    throw new \RuntimeException('Constructor missing prop');
                }
                $constructorArgs[] = 'null';
                continue;
            }

            $constructorProperties[$name] = true;
            if (null === $errors && !$property->optional) {
                $constructorArgs[] = $property->generateDenormalization($dataVar, $bodyBuilder, $path);
                continue;
            }

            if (!$hasDefault || $positionalDefaults) {
                $argument = $bodyBuilder->newVariable();
                $assignment = $property->generateAssignment($argument, $dataVar, $bodyBuilder, $path, $errors);
                if ($property->optional) {
                    // Fill positions for required nullable arguments and before variadic arguments.
                    $default = $hasDefault ? $this->generateDefaultArgument($name) : 'null';
                    $assignment .= " else {\n    {$argument} = {$default};\n}";
                }
                $bodyBuilder->addStatement($assignment);
                $constructorArgs[] = $argument;
                continue;
            }

            if (null === $optionalArgs) {
                $optionalArgs = $bodyBuilder->newVariable();
                $bodyBuilder->addStatement("{$optionalArgs} = []");
            }
            $bodyBuilder->addStatement($property->generateAssignment(
                "{$optionalArgs}['{$name}']",
                $dataVar,
                $bodyBuilder,
                $path,
                $errors,
            ));
        }
        if (null !== $optionalArgs) {
            $constructorArgs[] = "...{$optionalArgs}";
        }
        $code .= $constructorArgs ? "\n" . implode(",\n", $constructorArgs) . "\n)" : ')';

        $objectVar = null;
        $assignments = [];
        foreach ($this->properties as $name => $generator) {
            if (isset($constructorProperties[$name])) {
                continue;
            }

            $objectVar ??= $bodyBuilder->newVariable();
            if (null === $errors) {
                $assignments[] = $generator->generateAssignment(
                    "{$objectVar}->{$name}",
                    $dataVar,
                    $bodyBuilder,
                    $path,
                    null,
                );
                continue;
            }

            // Collect stored field errors before constructing the object.
            $value = $bodyBuilder->newVariable();
            $bodyBuilder->addStatement($generator->generateAssignment($value, $dataVar, $bodyBuilder, $path, $errors));
            $assignment = "{$objectVar}->{$name} = {$value}";
            $assignments[] = $generator->optional
                ? "if (\\array_key_exists('{$name}', {$dataVar})) { {$assignment}; }"
                : $assignment;
        }

        $bodyBuilder->throwCollectedErrors($errors);
        if (null === $objectVar) {
            return $code;
        }

        $bodyBuilder->addStatement("{$objectVar} = {$code}");
        foreach ($assignments as $assignment) {
            $bodyBuilder->addStatement($assignment);
        }

        return $objectVar;
    }

    private function generateDefaultArgument(string $name): string
    {
        $class = PhpCode::classLiteral($this->refClass->getName());

        return "new \\ReflectionParameter([{$class}, '__construct'], '{$name}')->getDefaultValue()";
    }

    public function getExpectedDenormalizedType(): Type
    {
        $shape = [];
        foreach ($this->properties as $name => $generator) {
            $shape[$name] = ['type' => $generator->getExpectedDenormalizedType(), 'optional' => $generator->optional];
        }

        return Type::arrayShape($shape);
    }
}
