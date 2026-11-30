<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Uid\UuidV4;
use Ultra\Mapper\RuntimeNormalizerInterface;
use Ultra\Mapper\Tests\Fixtures\AssemblyRecord;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\InnerValue;
use Ultra\Mapper\Tests\Fixtures\MultiTypeRuntimeEmailNormalizer;
use Ultra\Mapper\Tests\Fixtures\RuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\SecondaryRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\TemporalValue;
use Ultra\Mapper\Tests\Fixtures\UuidRecord;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Bundle\MapperCompilerPass;
use Ultra\Mapper_Bundle\MapperExtension;
use Ultra\Mapper_Bundle\TagNames;
use Ultra\SymfonyBundle\UltraBundle;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
#[CoversNamespace('Ultra\Mapper_Bundle')]
final class ContainerCompilationTest extends MapperTestCase
{
    public function test_configuration_compiles_tagged_and_attributed_types_with_runtime_normalizers(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory . '/build');
        $container->setParameter('email_normalizer_class', MultiTypeRuntimeEmailNormalizer::class);
        new MapperExtension(generationNamespace: $this->generationNamespace, allowRuntimeGeneration: false)->build(
            $container,
        );
        $container->getDefinition(UltraNormalizer::class)->setPublic(true);
        $container->setDefinition('record', new Definition(\stdClass::class)->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => AssemblyRecord::class,
        ]));
        $container->setDefinition('uuid_record', new Definition(
            \stdClass::class,
        )->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => UuidRecord::class,
        ]));
        $container->setDefinition(
            InnerValue::class,
            new Definition(InnerValue::class)
                ->setAutoconfigured(true)
                ->setPublic(true),
        );
        $container->setDefinition(
            'email_normalizer',
            new Definition('%email_normalizer_class%')
                ->setAutoconfigured(true)
                ->setPublic(true),
        );

        $container->compile();

        $cache = $this->directory . '/build/mapper';
        $compiled = $this->generatedFiles($cache);
        static::assertNotEmpty($compiled);
        $normalizer = $container->get(UltraNormalizer::class);
        static::assertInstanceOf(UltraNormalizer::class, $normalizer);
        $normalizer->registerRuntimeNormalizer($container->get('email_normalizer'));
        $record = new AssemblyRecord(
            new RuntimeEmail('primary@example.test'),
            new SecondaryRuntimeEmail('secondary@example.test'),
        );
        $representation = [
            'primary' => 'runtime-email:primary@example.test',
            'secondary' => 'runtime-email:secondary@example.test',
        ];

        static::assertSame($representation, $normalizer->toScalar($record));
        static::assertEquals($record, $normalizer->fromScalar($representation, AssemblyRecord::class));
        static::assertSame(42, $normalizer->toScalar(new InnerValue(42)));
        static::assertEquals(new InnerValue(42), $normalizer->fromScalar(42, InnerValue::class));
        $uuidRecord = new UuidRecord(new UuidV4('12345678-1234-4234-8234-123456789abc'));
        $uuidRepresentation = ['id' => '12345678-1234-4234-8234-123456789abc', 'optional' => null];
        static::assertSame($uuidRepresentation, $normalizer->toScalar($uuidRecord));
        static::assertEquals($uuidRecord, $normalizer->fromScalar($uuidRepresentation, UuidRecord::class));
        static::assertSame($compiled, $this->generatedFiles($cache));
    }

    /** @param array{mapper?: array{allow_runtime_generation: bool}} $bundleConfig */
    #[DataProvider('disabledRuntimeGeneration')]
    public function test_configuration_can_disable_runtime_generation(
        bool $extensionAllowsGeneration,
        array $bundleConfig,
    ): void {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory . '/build');
        $bundle = new UltraBundle([new MapperExtension(
            generationNamespace: $this->generationNamespace,
            allowRuntimeGeneration: $extensionAllowsGeneration,
        )]);
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension('ultra', $bundleConfig);
        $container->getDefinition(UltraNormalizer::class)->setPublic(true);
        $container->compile();

        $normalizer = $container->get(UltraNormalizer::class);
        static::assertInstanceOf(UltraNormalizer::class, $normalizer);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No normalizer available for class ' . Foo::class);

        $normalizer->toScalar(new Foo(42, 'bar'));
    }

    /** @return iterable<string, array{bool, array{mapper?: array{allow_runtime_generation: bool}}}> */
    public static function disabledRuntimeGeneration(): iterable
    {
        yield 'mapper extension' => [false, []];
        yield 'bundle configuration overrides the extension default' => [
            true,
            ['mapper' => [
                'allow_runtime_generation' => false,
            ]],
        ];
    }

    /** @param array{mapper: array{allow_runtime_generation?: bool, default_context?: array<string, string>}} $bundleConfig */
    #[DataProvider('dateDefaults')]
    public function test_application_date_defaults_apply_to_precompiled_normalizers(
        array $bundleConfig,
        string $expectedDate,
    ): void {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory . '/build');
        $bundle = new UltraBundle([new MapperExtension(
            generationNamespace: $this->generationNamespace,
            allowRuntimeGeneration: false,
            defaultContext: ['datetime_format' => 'Y-m-d'],
        )]);
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension('ultra', $bundleConfig);
        $container->getDefinition(UltraNormalizer::class)->setPublic(true);
        $container->setDefinition('date_record', new Definition(
            \stdClass::class,
        )->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => TemporalValue::class,
        ]));
        $container->compile();

        $normalizer = $container->get(UltraNormalizer::class);
        static::assertInstanceOf(UltraNormalizer::class, $normalizer);
        $record = new TemporalValue(new \DateTimeImmutable('2024-06-01T12:34:56.654321+02:00'));

        static::assertSame(['date' => $expectedDate], $normalizer->toScalar($record));
        static::assertSame(['date' => '06.01.2024'], $normalizer->toScalar($record, ['datetime_format' => 'm.d.Y']));
        static::assertEquals($record, $normalizer->fromScalar([
            'date' => '2024-06-01 12:34:56.654321+02',
        ], TemporalValue::class));
    }

    /** @return iterable<string, array{array{mapper: array{allow_runtime_generation?: bool, default_context?: array<string, string>}}, string}> */
    public static function dateDefaults(): iterable
    {
        yield 'mapper extension' => [['mapper' => ['allow_runtime_generation' => false]], '2024-06-01'];
        yield 'bundle configuration overrides the extension context' => [
            ['mapper' => ['default_context' => ['datetime_format' => 'd/m/Y']]],
            '01/06/2024',
        ];
    }

    #[DataProvider('invalidConfiguration')]
    public function test_invalid_tag_configuration_is_rejected(
        string $tag,
        ?string $class,
        array $attributes,
        string $exception,
        string $reason,
        array $parameters = [],
    ): void {
        $container = new ContainerBuilder();
        foreach ($parameters as $name => $value) {
            $container->setParameter($name, $value);
        }
        $definition = new Definition($class);
        if (TagNames::NORMALIZABLE === $tag) {
            $definition->addResourceTag($tag, $attributes);
        } else {
            $definition->addTag($tag, $attributes);
        }
        $container->setDefinition('invalid', $definition);
        $this->expectException($exception);
        $this->expectExceptionMessage($reason);

        new MapperCompilerPass(
            $this->directory . '/normalizers',
            generationNamespace: $this->generationNamespace,
        )->process($container);
    }

    public static function invalidConfiguration(): iterable
    {
        yield 'normalizable service without a class' => [
            TagNames::NORMALIZABLE,
            null,
            [],
            \LogicException::class,
            'must have a class',
        ];
        yield 'missing normalizable class' => [
            TagNames::NORMALIZABLE,
            \stdClass::class,
            ['class' => 'Ultra\Mapper\Tests\MissingRecord'],
            \RuntimeException::class,
            'missing class',
        ];
        yield 'non-string normalizable class' => [
            TagNames::NORMALIZABLE,
            \stdClass::class,
            ['class' => 42],
            \LogicException::class,
            'has no class',
        ];
        yield 'non-string runtime class parameter' => [
            TagNames::RUNTIME_NORMALIZER,
            '%runtime_class%',
            [],
            \LogicException::class,
            'must implement',
            ['runtime_class' => 42],
        ];
        yield 'runtime service without a class' => [
            TagNames::RUNTIME_NORMALIZER,
            null,
            [],
            \LogicException::class,
            'has no class',
        ];
        yield 'runtime interface used as a service class' => [
            TagNames::RUNTIME_NORMALIZER,
            RuntimeNormalizerInterface::class,
            [],
            \LogicException::class,
            'must implement',
        ];
        yield 'runtime service without the interface' => [
            TagNames::RUNTIME_NORMALIZER,
            \stdClass::class,
            [],
            \LogicException::class,
            'must implement',
        ];
    }
}
