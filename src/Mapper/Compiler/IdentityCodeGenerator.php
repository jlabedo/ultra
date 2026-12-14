<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Ultra\Mapper\Path;

readonly class IdentityCodeGenerator implements CodeGenerator
{
    public function __construct(
        private Type $type,
        private bool $typeCheck,
    ) {}

    public function generateNormalization(string $objectVar): string
    {
        return $objectVar;
    }

    public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
    {
        if ($this->typeCheck && $this->type instanceof CollectionType) {
            $item = $this->type->getCollectionValueType();
            if (
                $item instanceof BuiltinType
                && in_array($item->getTypeIdentifier()->value, ['int', 'float', 'bool', 'string'], true)
            ) {
                return new CollectionCodeGenerator(new self($item, true))->generateDenormalization(
                    $dataVar,
                    $bodyBuilder,
                    $path,
                );
            }
            $bodyBuilder->requireArray($dataVar, $path);
        }
        if ($this->typeCheck && $this->type instanceof BuiltinType) {
            $typeName = $this->type->getTypeIdentifier()->value;
            $typeCheck = match ($typeName) {
                'int' => "is_int({$dataVar})",
                'string' => "is_string({$dataVar})",
                'float' => "is_float({$dataVar}) || is_int({$dataVar})",
                'bool' => "is_bool({$dataVar})",
                default => '',
            };
            if ($typeCheck) {
                $value = 'float' === $typeName ? "(float) {$dataVar}" : $dataVar;
                return <<<PHP
                    ({$typeCheck}
                        ? {$value}
                        : \$context->resolveTypeMismatch({$dataVar}, '{$typeName}', {$path->generateRuntimeContextCall()})
                    )
                    PHP;
            }
        }

        return $dataVar;
    }

    public function getExpectedDenormalizedType(): Type
    {
        return $this->type;
    }
}
