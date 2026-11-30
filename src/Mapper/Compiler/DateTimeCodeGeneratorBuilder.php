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

            public function __construct(
                private string $class,
                private ?DateFormat $configuration,
            ) {}

            public function generateNormalization(string $objectVar): string
            {
                $format = $this->generateFormat('$context');

                return "{$objectVar}->format({$format})";
            }

            public function generateDenormalization(string $dataVar, MethodBodyBuilder $bodyBuilder, Path $path): string
            {
                $date = $bodyBuilder->newVariable();
                $format = $this->generateFormat('$context->values');
                // Reset omitted date and time components before interpreting the input.
                $parserFormat = $this->generateFormat('$context->values', '!');
                $exception = DenormalizationException::class;

                $bodyBuilder->addStatement(<<<PHP
                    try {
                        {$date} = \\is_string({$dataVar}) ? \\{$this->class}::createFromFormat({$parserFormat}, {$dataVar}) : false;
                    } catch (\\ValueError) {
                        {$date} = false;
                    }
                    if (false === {$date} || false !== \\{$this->class}::getLastErrors()) {
                        throw new \\{$exception}(
                            "Invalid date for {$this->class} at path {{$path->generateRuntimeContextCall()}}: expected format '" . {$format} . "'"
                        );
                    }
                    PHP);

                return $date;
            }

            public function getExpectedDenormalizedType(): Type
            {
                return Type::string();
            }

            private function generateFormat(string $context, string $prefix = ''): string
            {
                $key = $this->configuration?->contextKey;
                $format = $this->configuration->format ?? null;
                if (null === $key) {
                    return self::exportLiteral($prefix . ($format ?? self::DEFAULT_FORMAT));
                }

                $access = $context . '[' . self::exportLiteral($key) . ']';
                if (null !== $format) {
                    $access = "({$access} ?? " . self::exportLiteral($format) . ')';
                }

                return '' === $prefix ? $access : self::exportLiteral($prefix) . " . {$access}";
            }

            private static function exportLiteral(string $value): string
            {
                return implode(' . "\n" . ', array_map(PhpCode::exportString(...), explode("\n", $value)));
            }
        };
    }
}
