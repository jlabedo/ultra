<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;
use Ultra\Mapper\Exception\UnsupportedMappingDirectionException;
use Ultra\Mapper\MappingDirection;
use Ultra\Mapper\MappingDirections;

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
     */
    public function __construct(
        array $runtimeNormalizers = [],
        private readonly ?MappingDirections $directions = null,
    ) {
        $this->typeResolver = TypeResolver::create();
        // Register default builders in order of specificity
        $this->registerBuilder(new RuntimeNormalizerCallCodeGeneratorBuilder($runtimeNormalizers));
        $this->registerBuilder(new DateTimeCodeGeneratorBuilder());
        $this->registerBuilder(new SymfonyUuidCodeGeneratorBuilder());
        $this->registerBuilder(new BackedEnumPropertyCodeGeneratorBuilder());
        $this->registerBuilder(new ValueObjectPropertyCodeGeneratorBuilder());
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

    public function getCodeGenerator(mixed $type, CodeGeneratorContext $context): CodeGenerator
    {
        if ($type instanceof \ReflectionProperty) {
            if (null === $context->path) {
                $context = $context->with(path: $type->getDeclaringClass()->getName());
            }
            $context = $context->withPathSegment($type->getName());
        }
        if (!$type instanceof Type) {
            $type = $this->typeResolver->resolve($type);
        }
        if ($type instanceof ObjectType) {
            $class = $type->getClassName();
            $direction = $this->directions?->forType($class) ?? MappingDirection::Both;
            if ($context->direction->allowsNormalization() && !$direction->allowsNormalization()) {
                throw UnsupportedMappingDirectionException::forType($class, 'normalization', $context->path);
            }
            if ($context->direction->allowsDenormalization() && !$direction->allowsDenormalization()) {
                throw UnsupportedMappingDirectionException::forType($class, 'denormalization', $context->path);
            }
            $this->objectTypes[$class] = true;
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
