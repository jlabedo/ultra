<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Ultra\CodeGeneration\PhpCode;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;

class ObjectPropertyCodeGenerator implements CodeGenerator
{
    public function __construct(
        public readonly string $name,
        private CodeGenerator $next,
        private bool $typeCheck,
        public readonly bool $optional = false,
    ) {}

    public function generateNormalization(string $objectVar): string
    {
        return $this->next->generateNormalization("{$objectVar}->{$this->name}");
    }

    public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
    {
        if ($this->typeCheck && !$this->optional) {
            $denormalizationException = DenormalizationException::class;
            $propertyPath = $path->add($this->name)->generateRuntimeContextCall();
            $bodyBuilder->addStatement(<<<PHP
                // ObjectPropertyCodeGenerator for {$this->name} (\$dataVar = {$dataVar}) ({$path})
                if (! \\array_key_exists('{$this->name}', {$dataVar})) {
                    throw \\{$denormalizationException}::atPath("Missing required property '{$this->name}'", {$propertyPath});
                }
                PHP);
        }

        return $this->next->generateDenormalization(
            "{$dataVar}['{$this->name}']",
            $bodyBuilder,
            $path->add($this->name),
        );
    }

    public function generateAssignment(
        string $target,
        string $dataVar,
        MethodBodyBuilder $bodyBuilder,
        Path $path,
        ?string $errors,
    ): string {
        $assignmentBody = $this->optional || null !== $errors ? $bodyBuilder->newScope() : $bodyBuilder;
        $value = $this->generateDenormalization($dataVar, $assignmentBody, $path);
        $assignment = "{$target} = {$value}";
        if (null === $errors && !$this->optional) {
            return $assignment;
        }
        $assignmentBody->addStatement($assignment);
        $assignment = null === $errors ? $assignmentBody->getCode() : $assignmentBody->catchingErrors($errors);
        if (!$this->optional) {
            return $assignment;
        }

        $statements = PhpCode::from($assignment)->indent();

        return "if (\\array_key_exists('{$this->name}', {$dataVar})) {\n{$statements}\n}";
    }

    public function getExpectedDenormalizedType(): Type
    {
        return $this->next->getExpectedDenormalizedType();
    }
}
