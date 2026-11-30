<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Process\Process;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\UnsupportedMappingDirectionException;
use Ultra\Mapper\GeneratedNormalizerName;
use Ultra\Mapper\NormalizerInterface;
use Ultra\Mapper\Tests\Fixtures\ExportRecord;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\OrderWithLines;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Bundle\MapperCompilerPass;
use Ultra\Mapper_Bundle\TagNames;
use Ultra\Mapper_Compiler\NormalizerGenerator;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
#[CoversNamespace('Ultra\Mapper_Bundle')]
final class CompilationLifecycleTest extends MapperTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_standalone_use_has_a_working_default_cache(): void
    {
        $cache = dirname(__DIR__, 3) . '/var/normalizer_cache';
        $this->extraDirectories[] = $cache;
        $this->removeDirectory($cache);
        $normalizer = new UltraNormalizer();

        static::assertSame(['id' => 42, 'name' => 'bar'], $normalizer->toScalar(new Foo(42, 'bar')));
        static::assertNotEmpty($this->generatedFiles($cache));
    }

    public function test_first_use_generates_a_file_and_the_instance_reuses_its_normalizer(): void
    {
        $normalizer = $this->normalizer();
        $cache = $this->directory . '/normalizers';
        static::assertSame([], $this->generatedFiles($cache));

        static::assertSame(['id' => 42, 'name' => 'bar'], $normalizer->toScalar(new Foo(42, 'bar')));
        $files = $this->generatedFiles($cache);
        static::assertNotEmpty($files);
        foreach (array_keys($files) as $file) {
            unlink($file);
        }

        static::assertEquals(new Foo(42, 'bar'), $normalizer->fromScalar(['id' => 42, 'name' => 'bar'], Foo::class));
        static::assertSame([], $this->generatedFiles($cache));
    }

    /** @param class-string $type */
    #[DataProvider('missingNormalizerTypes')]
    public function test_disabling_runtime_generation_reports_the_class_with_no_normalizer(string $type): void
    {
        $cache = $this->directory . '/normalizers';
        $normalizer = new UltraNormalizer(
            $cache,
            generationNamespace: $this->generationNamespace,
            allowRuntimeGeneration: false,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No normalizer available for class ' . $type);

        try {
            $normalizer->fromScalar(['id' => 42], $type);
        } finally {
            static::assertDirectoryDoesNotExist($cache);
        }
    }

    /** @return iterable<string, array{class-string}> */
    public static function missingNormalizerTypes(): iterable
    {
        yield 'both directions' => [Foo::class];
        yield 'normalization only' => [ExportRecord::class];
    }

    public function test_first_call_in_a_disabled_direction_loads_the_generated_normalizer(): void
    {
        $normalizer = $this->normalizer();
        $cache = $this->directory . '/normalizers';
        static::assertSame([], $this->generatedFiles($cache));

        $this->expectException(UnsupportedMappingDirectionException::class);
        $this->expectExceptionMessage(ExportRecord::class);

        try {
            $normalizer->fromScalar(['id' => 42], ExportRecord::class);
        } finally {
            static::assertCount(1, $this->generatedFiles($cache));
        }
    }

    public function test_precompiled_one_way_normalizer_supports_the_common_interface(): void
    {
        $cache = $this->directory . '/normalizers';
        mkdir($cache, 0o700, true);
        $class = GeneratedNormalizerName::forType(ExportRecord::class, $this->generationNamespace);
        $file = $cache . '/' . GeneratedNormalizerName::cacheFileName($class);
        file_put_contents($file, NormalizerGenerator::for(ExportRecord::class, $class, [])->generate());
        $normalizer = new UltraNormalizer(
            $cache,
            generationNamespace: $this->generationNamespace,
            allowRuntimeGeneration: false,
        );

        static::assertSame(['id' => 42], $normalizer->toScalar(new ExportRecord(42, 'database')));

        $generated = new $class();
        static::assertInstanceOf(NormalizerInterface::class, $generated);
        $this->expectException(UnsupportedMappingDirectionException::class);
        $this->expectExceptionMessage(ExportRecord::class);

        $generated->fromScalar(['id' => 42], ExportRecord::class, $normalizer, new DenormalizationContext());
    }

    public function test_precompiled_file_is_loaded_without_being_regenerated(): void
    {
        $cache = $this->directory . '/normalizers';
        $container = new ContainerBuilder();
        $container->setDefinition('record', new Definition(\stdClass::class)->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => Foo::class,
        ]));
        new MapperCompilerPass($cache, generationNamespace: $this->generationNamespace)->process($container);
        $compiled = $this->generatedFiles($cache);
        static::assertNotEmpty($compiled);
        // An old timestamp reveals even a byte-for-byte regeneration.
        $compiledAt = 946_684_800;
        foreach (array_keys($compiled) as $file) {
            touch($file, $compiledAt);
        }
        $includedBefore = get_included_files();
        $normalizer = new UltraNormalizer(
            $cache,
            generationNamespace: $this->generationNamespace,
            allowRuntimeGeneration: false,
        );

        static::assertEquals(new Foo(42, 'bar'), $normalizer->fromScalar(['id' => 42, 'name' => 'bar'], Foo::class));

        $loaded = array_diff(get_included_files(), $includedBefore);
        foreach (array_keys($compiled) as $file) {
            static::assertContains($file, $loaded);
            clearstatcache(true, $file);
            static::assertSame($compiledAt, filemtime($file));
        }
        static::assertSame($compiled, $this->generatedFiles($cache));
    }

    public function test_precompiled_normalizer_loads_colocated_classes_before_hydration(): void
    {
        $cache = $this->directory . '/normalizers';
        $container = new ContainerBuilder();
        $container->setDefinition('order', new Definition(\stdClass::class)->addResourceTag(TagNames::NORMALIZABLE, [
            'class' => OrderWithLines::class,
        ]));
        new MapperCompilerPass($cache, generationNamespace: $this->generationNamespace)->process($container);
        static::assertCount(1, $this->generatedFiles($cache));

        $process = new Process([
            PHP_BINARY,
            '-r',
            <<<'PHP'
                use Ultra\Mapper\Tests\Fixtures\OrderLine;
                use Ultra\Mapper\Tests\Fixtures\OrderWithLines;
                use Ultra\Mapper\UltraNormalizer;

                [, $autoload, $cache, $namespace] = $argv;
                require $autoload;
                if (class_exists(OrderLine::class)) {
                    throw new LogicException('The secondary class must depend on loading the order file.');
                }

                $mapper = new UltraNormalizer($cache, $namespace, allowRuntimeGeneration: false);
                $order = $mapper->fromScalar(['lines' => [['sku' => 'A']]], OrderWithLines::class);
                echo $order->lines[0]->sku;
                PHP,
            dirname(__DIR__, 3) . '/vendor/autoload.php',
            $cache,
            $this->generationNamespace,
        ]);

        static::assertSame(0, $process->run(), $process->getErrorOutput());
        static::assertSame('A', $process->getOutput());
    }

    public function test_unmapped_classes_in_the_same_file_do_not_trigger_an_autoload_call(): void
    {
        $file = NormalizerGenerator::for(Foo::class, $this->generationNamespace . '\\Record', []);

        static::assertStringNotContainsString('class_exists(', $file->generate());
    }

    #[DataProvider('generatedClassNames')]
    public function test_generated_files_can_be_loaded_with_the_requested_class_name(string $class): void
    {
        $class .= '_' . bin2hex(random_bytes(8));
        $normalizer = $this->normalizer();
        $file = $this->directory . '/normalizer.php';
        file_put_contents($file, NormalizerGenerator::for(Foo::class, $class, [])->generate());
        require $file;
        $generated = new $class();

        static::assertSame(['id' => 42, 'name' => 'bar'], $generated->toScalar(new Foo(42, 'bar'), $normalizer));
        static::assertEquals(
            new Foo(42, 'bar'),
            $generated->fromScalar(
                ['id' => 42, 'name' => 'bar'],
                Foo::class,
                $normalizer,
                new DenormalizationContext(),
            ),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function generatedClassNames(): iterable
    {
        yield 'global class' => ['MapperTestGeneratedNormalizer'];
        yield 'qualified class with leading separator' => ['\Ultra\Mapper\Tests\Generated\FooNormalizer'];
    }
}
