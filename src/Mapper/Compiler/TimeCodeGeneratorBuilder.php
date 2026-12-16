<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainDateTime;
use Ultra\Time\PlainTime;
use Ultra\Time\ZonedDateTime;

final class TimeCodeGeneratorBuilder implements CodeGeneratorBuilder
{
    public const array SCALAR_TYPES = [
        Instant::class => 'string',
        PlainDate::class => 'string',
        PlainDateTime::class => 'string',
        PlainTime::class => 'string',
        ZonedDateTime::class => 'string',
        Duration::class => 'int',
    ];

    public function supports(Type $type, CodeGeneratorContext $context): bool
    {
        return $type instanceof ObjectType && isset(self::SCALAR_TYPES[$type->getClassName()]);
    }

    public function build(
        Type $type,
        CodeGeneratorBuilderRegistry $registry,
        CodeGeneratorContext $context,
    ): CodeGenerator {
        if (!$type instanceof ObjectType) {
            throw new \InvalidArgumentException('Type must be ObjectType');
        }

        $class = $type->getClassName();
        $scalarType = 'int' === self::SCALAR_TYPES[$class] ? Type::int() : Type::string();
        $scalar = $registry->getCodeGenerator($scalarType, $context);

        return new class($class, $scalar) implements CodeGenerator {
            public function __construct(
                private string $class,
                private CodeGenerator $scalar,
            ) {}

            public function generateNormalization(string $objectVar): string
            {
                return match ($this->class) {
                    Duration::class => "{$objectVar}->inMicroseconds()",
                    Instant::class, ZonedDateTime::class => "(isset(\$context['datetime_format'])"
                        . " ? {$objectVar}->format(\$context['datetime_format']) : (string) {$objectVar})",
                    default => "(string) {$objectVar}",
                };
            }

            public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
            {
                $value = $this->scalar->generateDenormalization($dataVar, $bodyBuilder, $path);
                if (Duration::class === $this->class) {
                    return "\\{$this->class}::microseconds({$value})";
                }

                $parsed = $bodyBuilder->newVariable();
                $exception = DenormalizationException::class;
                $bodyBuilder->addStatement(<<<PHP
                    try {
                        {$parsed} = \\{$this->class}::parse({$value});
                    } catch (\\InvalidArgumentException) {
                        throw \\{$exception}::atPath("Invalid value for {$this->class}", {$path->generateRuntimeContextCall()});
                    }
                    PHP);

                return $parsed;
            }

            public function getExpectedDenormalizedType(): Type
            {
                return $this->scalar->getExpectedDenormalizedType();
            }
        };
    }
}
