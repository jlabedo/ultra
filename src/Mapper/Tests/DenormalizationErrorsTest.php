<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\MaxUuid;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\UuidV4;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;
use Ultra\Mapper\Tests\Fixtures\CustomerWithRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\DeepNest;
use Ultra\Mapper\Tests\Fixtures\EmailList;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\FormattedDates;
use Ultra\Mapper\Tests\Fixtures\MaybeAddress;
use Ultra\Mapper\Tests\Fixtures\MaybeAddressList;
use Ultra\Mapper\Tests\Fixtures\MultiUnion;
use Ultra\Mapper\Tests\Fixtures\RecordWithDefaults;
use Ultra\Mapper\Tests\Fixtures\RuntimeEmailNormalizer;
use Ultra\Mapper\Tests\Fixtures\RuntimeFormattedDates;
use Ultra\Mapper\Tests\Fixtures\StoredNullableAddress;
use Ultra\Mapper\Tests\Fixtures\StringAddressCollectionUnion;
use Ultra\Mapper\Tests\Fixtures\StringArrayUnion;
use Ultra\Mapper\Tests\Fixtures\TemporalValue;
use Ultra\Mapper\Tests\Fixtures\User;
use Ultra\Mapper\Tests\Fixtures\UuidList;
use Ultra\Mapper\Tests\Fixtures\UuidListRecords;
use Ultra\Mapper\Tests\Fixtures\UuidRecord;
use Ultra\Mapper\Tests\Support\MapperTestCase;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
final class DenormalizationErrorsTest extends MapperTestCase
{
    /**
     * @param class-string $type
     * @param array<string, mixed> $contextValues
     */
    #[DataProvider('invalidRepresentations')]
    public function test_invalid_representations_report_the_type_and_path(
        string $type,
        mixed $data,
        string $reason,
        string $path,
        bool $withPrefix = false,
        array $contextValues = [],
    ): void {
        $normalizer = $this->normalizer();
        $normalizer->registerRuntimeNormalizer(new RuntimeEmailNormalizer());
        $context = new DenormalizationContext($withPrefix ? Path::new()->add('payload') : null, $contextValues);

        try {
            $normalizer->fromScalar($data, $type, $context);
            static::fail('Expected invalid representation to be rejected.');
        } catch (DenormalizationException $exception) {
            static::assertStringContainsString($reason, $exception->getMessage());
            static::assertStringContainsString($path, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{class-string, mixed, string, string, 4?: bool, 5?: array<string, mixed>}> */
    public static function invalidRepresentations(): iterable
    {
        yield 'scalar type' => [Foo::class, ['id' => '42', 'name' => 'bar'], 'expected int', '[id]'];
        yield 'date at root does not match the default format' => [
            \DateTimeImmutable::class,
            '2024-06-01',
            'Invalid date',
            '[payload]',
            true,
        ];
        yield 'date at root must be a string' => [\DateTime::class, 42, 'Invalid date', '[payload]', true];
        yield 'date at root contains a null byte' => [
            \DateTimeImmutable::class,
            "2024-06-01T12:34:56.654321+02:00\0",
            'Invalid date',
            '[payload]',
            true,
        ];
        yield 'date in a nullable property overflows the calendar in the default format' => [
            TemporalValue::class,
            ['date' => '2024-02-31T12:34:56.654321+02:00'],
            'Invalid date',
            '[date]',
        ];
        $dates = ['configurable' => null, 'plain' => '2024-06-01T12:34:56.654321+02:00'];
        yield 'date does not match the attribute format' => [
            FormattedDates::class,
            ['fixed' => $dates['plain']] + $dates,
            'Invalid date',
            '[fixed]',
        ];
        yield 'date overflows the calendar' => [
            FormattedDates::class,
            ['fixed' => '31/02/2024 12:34:56.654321+02:00'] + $dates,
            'Invalid date',
            '[fixed]',
        ];
        yield 'nested date does not match the format from the context' => [
            RuntimeFormattedDates::class,
            ['dates' => ['start' => ['date' => '2024-06-01']]],
            'Invalid date',
            '[payload][dates][start][date]',
            true,
            ['date_format' => 'd/m/Y'],
        ];
        yield 'malformed UUID at root' => [UuidV4::class, 'invalid', 'Invalid UUID', '[payload]', true];
        yield 'non-string UUID at root' => [UuidV4::class, 42, 'Invalid UUID', '[payload]', true];
        yield 'nil UUID rejects another value' => [
            NilUuid::class,
            '12345678-1234-4234-8234-123456789abc',
            'Invalid UUID',
            '[payload]',
            true,
        ];
        yield 'max UUID rejects another value' => [
            MaxUuid::class,
            '12345678-1234-4234-8234-123456789abc',
            'Invalid UUID',
            '[payload]',
            true,
        ];
        yield 'malformed UUID property' => [
            UuidRecord::class,
            ['id' => 'invalid', 'optional' => null],
            'Invalid UUID',
            '[payload][id]',
            true,
        ];
        yield 'UUID version mismatch' => [
            UuidRecord::class,
            ['id' => '12345678-1234-4234-8234-123456789abc', 'optional' => '12345678-1234-7234-8234-123456789abc'],
            'Invalid UUID',
            '[optional]',
        ];
        yield 'UUID collection element' => [UuidList::class, ['primary' => 'invalid'], 'Invalid UUID', '[primary]'];
        yield 'nullable UUID list element inside a keyed collection' => [
            UuidListRecords::class,
            ['records' => ['source' => ['ids' => ['12345678-1234-4234-8234-123456789abc', 'invalid']]]],
            'Invalid UUID',
            '[payload][records][source][ids][1]',
            true,
        ];
        yield 'required property' => [Foo::class, ['name' => 'bar'], 'Missing required property', '[id]'];
        yield 'missing nullable stored property without a default' => [
            StoredNullableAddress::class,
            [],
            'Missing required property',
            '[address]',
        ];
        yield 'invalid nullable constructor argument' => [
            MaybeAddress::class,
            ['address' => 42],
            'does not match any type',
            '[address]',
        ];
        yield 'explicit null for a non-nullable defaulted property' => [
            RecordWithDefaults::class,
            ['id' => 42, 'region' => null],
            'expected string',
            '[region]',
        ];
        yield 'collection element' => [EmailList::class, ['a@example.test', 123], 'expected string', '[1]'];
        yield 'nested nullable collection element' => [
            MaybeAddressList::class,
            ['addresses' => ['primary' => ['address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000]]]],
            'expected string',
            '[payload][addresses][primary][address][zip]',
            true,
        ];
        yield 'nested object' => [
            User::class,
            [
                'username' => 'bob',
                'address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000],
            ],
            'expected string',
            '[address][zip]',
        ];
        yield 'deep object' => [
            DeepNest::class,
            [
                'user' => ['username' => 'deep', 'address' => ['street' => 'Galaxy', 'city' => 'Cosmos', 'zip' => 42]],
                'emails' => ['deep@example.test'],
            ],
            'expected string',
            '[user][address][zip]',
        ];
        yield 'union with caller context' => [
            MultiUnion::class,
            ['value' => ['invalid']],
            'does not match any type',
            '[payload][value]',
            true,
        ];
        yield 'wrong type in a string, array and null union' => [
            StringArrayUnion::class,
            ['value' => false],
            'does not match any type',
            '[payload][value]',
            true,
        ];
        yield 'invalid element of a collection in a union' => [
            StringAddressCollectionUnion::class,
            ['value' => ['home' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000]]],
            'expected string',
            '[payload][value][home][zip]',
            true,
        ];
        yield 'custom normalizer with caller context' => [
            CustomerWithRuntimeEmail::class,
            [
                'name' => 'Ada',
                'email' => 'invalid',
                'phone' => '123',
            ],
            'expected runtime email',
            '[payload][email]',
            true,
        ];
    }

    public function test_paths_keep_existing_segments_and_render_runtime_variables(): void
    {
        $root = Path::new();
        $path = $root->add('foo', 'bar', 42);

        static::assertSame('', (string) $root);
        static::assertSame('[foo][bar][42]', (string) $path);
        static::assertSame("['foo', 'bar', 42, \$k]", $path->toArrayString(['$k']));
        static::assertSame("'foo', 'bar', 42", $path->toList());
        static::assertSame("['foo']['bar'][42][\$k]", $path->addVariable('$k')->toArrayAccess());
        static::assertSame('$k', (string) Path::var('$k'));
        static::assertSame('$k', (string) Path::var('k'));
    }
}
