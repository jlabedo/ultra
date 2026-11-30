<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Ultra\Mapper\Exception\UnsupportedMappingDirectionException;
use Ultra\Mapper\MappingDirection;
use Ultra\Mapper\Tests\Fixtures\Address;
use Ultra\Mapper\Tests\Fixtures\AddressArrayUnion;
use Ultra\Mapper\Tests\Fixtures\ExportBatch;
use Ultra\Mapper\Tests\Fixtures\ExportRecord;
use Ultra\Mapper\Tests\Fixtures\ImportEnvelope;
use Ultra\Mapper\Tests\Fixtures\ImportToken;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Mapper\UltraNormalizer;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
final class MappingDirectionTest extends MapperTestCase
{
    public function test_normalization_only_type_can_have_an_unmapped_constructor_argument(): void
    {
        $normalizer = $this->normalizer();
        $record = new ExportRecord(42, 'database');

        static::assertSame(['id' => 42], $normalizer->toScalar($record));
        static::assertSame(['items' => [['id' => 42]]], $normalizer->toScalar(new ExportBatch([$record])));

        $this->expectException(UnsupportedMappingDirectionException::class);
        $this->expectExceptionMessageMatches('/denormalization.*ExportRecord|ExportRecord.*denormalization/i');

        $normalizer->fromScalar(['id' => 42], ExportRecord::class);
    }

    public function test_denormalization_only_value_can_be_hydrated(): void
    {
        $normalizer = $this->normalizer();
        $token = $normalizer->fromScalar('input', ImportToken::class);

        static::assertEquals(new ImportToken('input'), $token);

        $this->expectException(UnsupportedMappingDirectionException::class);
        $this->expectExceptionMessageMatches('/\bnormalization\b.*ImportToken|ImportToken.*\bnormalization\b/i');

        $normalizer->toScalar($token);
    }

    public function test_configuration_can_enable_both_operations_for_an_attributed_type(): void
    {
        $normalizer = new UltraNormalizer(
            $this->directory . '/normalizers',
            generationNamespace: $this->generationNamespace,
            directions: [ImportToken::class => MappingDirection::Both],
        );
        $token = new ImportToken('configured');

        static::assertSame('configured', $normalizer->toScalar($token));
        static::assertEquals($token, $normalizer->fromScalar('configured', ImportToken::class));
    }

    public function test_normalization_only_union_can_have_overlapping_output_representations(): void
    {
        $normalizer = new UltraNormalizer(
            $this->directory . '/normalizers',
            generationNamespace: $this->generationNamespace,
            directions: [AddressArrayUnion::class => MappingDirection::NormalizeOnly],
        );
        $data = ['street' => 'Main', 'city' => 'Paris', 'zip' => '75000'];

        static::assertSame(['value' => $data], $normalizer->toScalar(new AddressArrayUnion(new Address(...$data))));
        static::assertSame(['value' => $data], $normalizer->toScalar(new AddressArrayUnion($data)));
    }

    public function test_incompatible_collection_item_reports_its_path_during_compilation(): void
    {
        $normalizer = new UltraNormalizer(
            $this->directory . '/normalizers',
            generationNamespace: $this->generationNamespace,
            directions: [ExportBatch::class => MappingDirection::Both],
        );

        try {
            $normalizer->fromScalar(['items' => []], ExportBatch::class);
            static::fail('Expected compilation to reject a collection of normalization-only items.');
        } catch (UnsupportedMappingDirectionException $exception) {
            static::assertStringContainsString(ExportBatch::class . '[items][*]', $exception->getMessage());
            static::assertStringContainsString(ExportRecord::class, $exception->getMessage());
        }
    }

    public function test_incompatible_nullable_property_reports_its_path_during_compilation(): void
    {
        try {
            $this->normalizer()->toScalar(new ImportEnvelope(null));
            static::fail('Expected compilation to reject a denormalization-only property.');
        } catch (UnsupportedMappingDirectionException $exception) {
            static::assertStringContainsString(ImportEnvelope::class . '[token]', $exception->getMessage());
            static::assertStringContainsString(ImportToken::class, $exception->getMessage());
        }
    }
}
