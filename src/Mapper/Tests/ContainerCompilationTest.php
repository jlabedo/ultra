<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Uid\UuidV4;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\RuntimeNormalizerInterface;
use Ultra\Mapper\Tests\Fixtures\AssemblyRecord;
use Ultra\Mapper\Tests\Fixtures\CustomerWithRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\InnerValue;
use Ultra\Mapper\Tests\Fixtures\MultiTypeRuntimeEmailNormalizer;
use Ultra\Mapper\Tests\Fixtures\PromotedAndNonPromoted;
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

    #[DataProvider('generationModes')]
    public function test_resource_options_apply_to_roots_and_inlined_types(bool $precompileParent): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory);
        $container->setParameter('email.as_value', true);
        new MapperExtension($this->generationNamespace, allowRuntimeGeneration: !$precompileParent)->build($container);
        $container->getDefinition(UltraNormalizer::class)->setPublic(true);
        $container->register('email', \stdClass::class)->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => RuntimeEmail::class,
            'as_value' => '%email.as_value%',
        ]);
        if ($precompileParent) {
            $container
                ->register(CustomerWithRuntimeEmail::class, CustomerWithRuntimeEmail::class)
                ->addResourceTag(TagNames::NORMALIZABLE, ['collect_denormalization_errors' => true])
                ->addResourceTag(TagNames::NORMALIZABLE);
        }
        $container->compile();
        $mapper = $container->get(UltraNormalizer::class);
        $email = new RuntimeEmail('alice@example.test');
        $customer = new CustomerWithRuntimeEmail('Alice', $email, '123');
        $data = ['name' => 'Alice', 'email' => 'alice@example.test', 'phone' => '123'];

        self::assertSame($data['email'], $mapper->toScalar($email));
        self::assertEquals($email, $mapper->fromScalar($data['email'], RuntimeEmail::class));
        self::assertSame($data, $mapper->toScalar($customer));
        self::assertEquals($customer, $mapper->fromScalar($data, CustomerWithRuntimeEmail::class));

        try {
            $mapper->fromScalar(
                ['email' => 42],
                CustomerWithRuntimeEmail::class,
                new DenormalizationContext(collectErrors: true),
            );
            self::fail('Expected mapping errors.');
        } catch (DenormalizationException $error) {
            self::assertSame(
                $precompileParent ? ['name', 'email', 'phone'] : ['name'],
                array_map(static fn($e) => (string) $e->path, $error->errors()),
            );
        }
    }

    public static function generationModes(): iterable
    {
        yield 'tagged parent' => [true];
        yield 'parent generated on first use' => [false];
    }

    public function test_explicit_tag_options_override_attributes(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory);
        new MapperExtension($this->generationNamespace, allowRuntimeGeneration: false)->build($container);
        $container->getDefinition(UltraNormalizer::class)->setPublic(true);
        $container
            ->register(InnerValue::class, InnerValue::class)
            ->setAutoconfigured(true)
            ->addResourceTag(TagNames::NORMALIZABLE, ['as_value' => false]);
        $container
            ->register(PromotedAndNonPromoted::class, PromotedAndNonPromoted::class)
            ->setAutoconfigured(true)
            ->addResourceTag(TagNames::NORMALIZABLE, ['collect_denormalization_errors' => false]);
        $container->compile();
        $mapper = $container->get(UltraNormalizer::class);
        self::assertSame(['inner' => 42], $mapper->toScalar(new InnerValue(42)));
        try {
            $mapper->fromScalar([], PromotedAndNonPromoted::class, new DenormalizationContext(collectErrors: true));
            self::fail('Expected a mapping error.');
        } catch (DenormalizationException $error) {
            self::assertCount(1, $error->errors());
        }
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

    public function test_conflicting_explicit_options_for_the_same_class_are_rejected(): void
    {
        $container = new ContainerBuilder();
        $container
            ->register(InnerValue::class, InnerValue::class)
            ->addResourceTag(TagNames::NORMALIZABLE, ['as_value' => true])
            ->addResourceTag(TagNames::NORMALIZABLE, ['as_value' => false]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Conflicting Mapper option "as_value"');
        new MapperCompilerPass($this->directory, $this->generationNamespace)->process($container);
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
        foreach (['as_value', 'collect_denormalization_errors'] as $option) {
            yield "non-boolean {$option}" => [
                TagNames::NORMALIZABLE,
                InnerValue::class,
                [$option => 'false'],
                \LogicException::class,
                $option,
            ];
        }
        yield 'invalid value wrapper' => [
            TagNames::NORMALIZABLE,
            Foo::class,
            ['as_value' => true],
            \LogicException::class,
            'exactly one instance property',
        ];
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
