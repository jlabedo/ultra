<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Ultra\CodeGeneration\PhpCode;
use Ultra\Mapper\Attribute\DateFormat;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;

class DateTimeCodeGeneratorBuilder implements CodeGeneratorBuilder
{
    private const array SUPPORTED_CLASSES = [
        \DateTime::class,
        \DateTimeImmutable::class,
        \DateTimeInterface::class,
    ];

    public function supports(Type $type, CodeGeneratorContext $context): bool
    {
        if (!$type instanceof ObjectType) {
            return false;
        }
        $class = $type->getClassName();

        return \in_array($class, self::SUPPORTED_CLASSES, true);
    }

    public function build(
        Type $type,
        CodeGeneratorBuilderRegistry $registry,
        CodeGeneratorContext $context,
    ): CodeGenerator {
        if (!$type instanceof ObjectType) {
            throw new \InvalidArgumentException('Type must be ObjectType');
        }

        $class = \DateTimeInterface::class === $type->getClassName()
            ? \DateTimeImmutable::class
            : $type->getClassName();

        /** @var DateFormat|null $configuration */
        $configuration = $context->getAttribute(DateFormat::class, 'property');

        return new class($class, $configuration) implements CodeGenerator {
            private const string DEFAULT_FORMAT = 'Y-m-d\TH:i:s.uP';
            private const string DEFAULT_CONTEXT_KEY = 'datetime_format';

            public function __construct(
                private string $class,
                private ?DateFormat $configuration,
            ) {}

            public function generateNormalization(string $objectVar): string
            {
                $format = $this->generateFormat();

                return "{$objectVar}->format({$format})";
            }

            public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
            {
                $date = $bodyBuilder->newVariable();
                $exception = DenormalizationException::class;

                $bodyBuilder->addStatement(<<<PHP
                    try {
                        {$date} = \\is_string({$dataVar}) && '' !== \\trim({$dataVar}) && !\\str_contains({$dataVar}, "\\0")
                            ? new \\{$this->class}({$dataVar})
                            : null;
                    } catch (\\DateMalformedStringException) {
                        {$date} = null;
                    }
                    if (null === {$date} || false !== \\{$this->class}::getLastErrors()) {
                        throw new \\{$exception}("Invalid date for {$this->class} at path {{$path->generateRuntimeContextCall()}}");
                    }
                    PHP);

                return $date;
            }

            public function getExpectedDenormalizedType(): Type
            {
                return Type::string();
            }

            private function generateFormat(): string
            {
                $key = $this->configuration?->contextKey;
                $format = $this->configuration?->format;
                if (null === $this->configuration) {
                    $key = self::DEFAULT_CONTEXT_KEY;
                    $format = self::DEFAULT_FORMAT;
                }

                if (null === $key) {
                    assert(null !== $format, 'DateFormat requires a format or a context key.');

                    return self::exportLiteral($format);
                }

                $key = self::exportLiteral($key);
                $access = "\$context[{$key}] ?? \$normalizer->defaultContext[{$key}]";

                return null === $format ? $access : $access . ' ?? ' . self::exportLiteral($format);
            }

            private static function exportLiteral(string $value): string
            {
                return implode(' . "\n" . ', array_map(PhpCode::exportString(...), explode("\n", $value)));
            }
        };
    }
}
