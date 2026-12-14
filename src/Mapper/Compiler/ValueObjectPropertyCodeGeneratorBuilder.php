<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Ultra\Mapper\Attribute\AsValue;

class ValueObjectPropertyCodeGeneratorBuilder implements CodeGeneratorBuilder
{
    /** @param array<class-string, bool> $asValue */
    public function __construct(
        private readonly array $asValue = [],
    ) {}

    public function supports(Type $type, CodeGeneratorContext $context): bool
    {
        if (!$type instanceof ObjectType) {
            return false;
        }
        $ref = new \ReflectionClass($type->getClassName());

        return $this->asValue[$type->getClassName()] ?? [] !== $ref->getAttributes(AsValue::class);
    }

    public function build(
        Type $type,
        CodeGeneratorBuilderRegistry $registry,
        CodeGeneratorContext $context,
    ): CodeGenerator {
        if (!$type instanceof ObjectType) {
            throw new \InvalidArgumentException('Type must be ObjectType');
        }
        $className = $type->getClassName();
        $ref = new \ReflectionClass($className);
        $props = self::storedProperties($ref);
        if (1 !== \count($props)) {
            throw new \LogicException(sprintf('AsValue class %s must have exactly one instance property.', $className));
        }
        $property = $props[0];
        $next = $registry->getCodeGenerator($property, $context);

        return new ValueObjectPropertyCodeGenerator($className, $property->getName(), $next);
    }

    /**
     * @return list<\ReflectionProperty>
     */
    private static function storedProperties(\ReflectionClass $ref): array
    {
        return array_values(array_filter(
            $ref->getProperties(),
            static fn(\ReflectionProperty $property): bool => !$property->isStatic() && !$property->isVirtual(),
        ));
    }
}
