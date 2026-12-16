<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;
use Ultra\Mapper\Attribute\DateFormat;

/**
 * Generates high-performance normalizer classes for objects and value objects.
 */
class CodeGeneratorBuilderRegistry
{
    private readonly TypeResolver $typeResolver;

    /** @var CodeGeneratorBuilder[] */
    private array $builders = [];

    /** @var array<class-string, true> */
    private array $objectTypes = [];

    /**
     * @param array<class-string, true> $runtimeNormalizers
     * @param array<class-string, bool> $asValue
     */
    public function __construct(array $runtimeNormalizers = [], array $asValue = [])
    {
        $this->typeResolver = TypeResolver::create();
        // Register default builders in order of specificity
        $this->registerBuilder(new RuntimeNormalizerCallCodeGeneratorBuilder($runtimeNormalizers));
        $this->registerBuilder(new DateTimeCodeGeneratorBuilder());
        $this->registerBuilder(new SymfonyUuidCodeGeneratorBuilder());
        $this->registerBuilder(new TimeCodeGeneratorBuilder());
        $this->registerBuilder(new BackedEnumPropertyCodeGeneratorBuilder());
        $this->registerBuilder(new ValueObjectPropertyCodeGeneratorBuilder($asValue));
        $this->registerBuilder(new ObjectCodeGeneratorBuilder());
        $this->registerBuilder(new NormalizerCallCodeGeneratorBuilder());
        $this->registerBuilder(new CollectionCodeGeneratorBuilder());
        $this->registerBuilder(new UnionPropertyCodeGeneratorBuilder());
        $this->registerBuilder(new IdentityCodeGeneratorBuilder());
    }

    public function registerBuilder(CodeGeneratorBuilder $builder): void
    {
        $this->builders[] = $builder;
    }

    /** A generic object uses its declared class for both builder selection and union dispatch. */
    public static function runtimeType(Type $type): Type
    {
        return $type instanceof GenericType && $type->getWrappedType() instanceof ObjectType
            ? $type->getWrappedType()
            : $type;
    }

    public function getCodeGenerator(mixed $type, CodeGeneratorContext $context): CodeGenerator
    {
        if ($type instanceof \ReflectionProperty) {
            $attribute = $type->getAttributes(DateFormat::class)[0] ?? null;
            if (null !== $attribute || null !== $context->getAttribute(DateFormat::class, 'property')) {
                $context = $context->withAttribute(DateFormat::class, 'property', $attribute?->newInstance());
            }
        }
        if (!$type instanceof Type) {
            $type = $this->typeResolver->resolve($type);
        }
        $type = self::runtimeType($type);
        if ($type instanceof ObjectType) {
            $this->objectTypes[$type->getClassName()] = true;
        }
        foreach ($this->builders as $builder) {
            if ($builder->supports($type, $context)) {
                return $builder->build($type, $this, $context);
            }
        }

        throw new \LogicException('No builder found for type ' . $type::class);
    }

    /** @return list<class-string> */
    public function getObjectTypes(): array
    {
        return array_keys($this->objectTypes);
    }
}
