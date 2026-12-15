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
use Ultra\Mapper\Tests\Fixtures\Booking;
use Ultra\Mapper\Tests\Fixtures\CustomerWithRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\DeepNest;
use Ultra\Mapper\Tests\Fixtures\EmailList;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\FormattedDates;
use Ultra\Mapper\Tests\Fixtures\MaybeAddress;
use Ultra\Mapper\Tests\Fixtures\MaybeAddressList;
use Ultra\Mapper\Tests\Fixtures\MultiUnion;
use Ultra\Mapper\Tests\Fixtures\PromotedAndNonPromoted;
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
    /** @param class-string $type */
    #[DataProvider('invalidRepresentations')]
    public function test_invalid_representations_report_the_type_and_path(
        string $type,
        mixed $data,
        string $reason,
        string $path,
        bool $withPrefix = false,
    ): void {
        $normalizer = $this->normalizer();
        $normalizer->registerRuntimeNormalizer(new RuntimeEmailNormalizer());
        $context = $withPrefix ? new DenormalizationContext(Path::new()->add('payload')) : null;

        try {
            $normalizer->fromScalar($data, $type, $context);
            static::fail('Expected invalid representation to be rejected.');
        } catch (DenormalizationException $exception) {
            static::assertStringContainsString($reason, $exception->getMessage());
            static::assertStringContainsString($path, $exception->getMessage());
            static::assertSame($path, (string) $exception->path);
        }
    }

    /** @return iterable<string, array{class-string, mixed, string, string, 4?: bool}> */
    public static function invalidRepresentations(): iterable
    {
        yield 'scalar type' => [Foo::class, ['id' => '42', 'name' => 'bar'], 'expected int', 'id'];
        yield 'unparseable date at root' => [
            \DateTimeImmutable::class,
            'not a date',
            'Invalid date',
            'payload',
            true,
        ];
        yield 'blank date at root' => [\DateTime::class, '  ', 'Invalid date', 'payload', true];
        yield 'date at root must be a string' => [\DateTime::class, 42, 'Invalid date', 'payload', true];
        yield 'date at root contains a null byte' => [
            \DateTimeImmutable::class,
            "2024-06-01T12:34:56.654321+02:00\0",
            'Invalid date',
            'payload',
            true,
        ];
        yield 'date in a nullable property overflows the calendar' => [
            TemporalValue::class,
            ['date' => '2024-02-31T12:34:56.654321+02:00'],
            'Invalid date',
            'date',
        ];
        $dates = ['configurable' => null, 'plain' => '2024-06-01T12:34:56.654321+02:00'];
        yield 'date in an annotated property overflows the calendar' => [
            FormattedDates::class,
            ['fixed' => '2024-02-31 12:34:56.654321+02'] + $dates,
            'Invalid date',
            'fixed',
        ];
        yield 'unparseable date in a nested annotated property' => [
            RuntimeFormattedDates::class,
            ['dates' => ['start' => ['date' => 'not a date']]],
            'Invalid date',
            'payload.dates[start].date',
            true,
        ];
        yield 'malformed UUID at root' => [UuidV4::class, 'invalid', 'Invalid UUID', 'payload', true];
        yield 'non-string UUID at root' => [UuidV4::class, 42, 'Invalid UUID', 'payload', true];
        yield 'nil UUID rejects another value' => [
            NilUuid::class,
            '12345678-1234-4234-8234-123456789abc',
            'Invalid UUID',
            'payload',
            true,
        ];
        yield 'max UUID rejects another value' => [
            MaxUuid::class,
            '12345678-1234-4234-8234-123456789abc',
            'Invalid UUID',
            'payload',
            true,
        ];
        yield 'malformed UUID property' => [
            UuidRecord::class,
            ['id' => 'invalid', 'optional' => null],
            'Invalid UUID',
            'payload.id',
            true,
        ];
        yield 'UUID version mismatch' => [
            UuidRecord::class,
            ['id' => '12345678-1234-4234-8234-123456789abc', 'optional' => '12345678-1234-7234-8234-123456789abc'],
            'Invalid UUID',
            'optional',
        ];
        yield 'UUID collection element' => [UuidList::class, ['primary' => 'invalid'], 'Invalid UUID', '[primary]'];
        yield 'nullable UUID list element inside a keyed collection' => [
            UuidListRecords::class,
            ['records' => ['source' => ['ids' => ['12345678-1234-4234-8234-123456789abc', 'invalid']]]],
            'Invalid UUID',
            'payload.records[source].ids[1]',
            true,
        ];
        yield 'required property' => [Foo::class, ['name' => 'bar'], 'Missing required property', 'id'];
        yield 'missing nullable stored property without a default' => [
            StoredNullableAddress::class,
            [],
            'Missing required property',
            'address',
        ];
        yield 'invalid nullable constructor argument' => [
            MaybeAddress::class,
            ['address' => 42],
            'does not match any type',
            'address',
        ];
        yield 'explicit null for a non-nullable defaulted property' => [
            RecordWithDefaults::class,
            ['id' => 42, 'region' => null],
            'expected string',
            'region',
        ];
        yield 'instant without an offset' => [
            Booking::class,
            [
                'date' => '2026-03-28',
                'time' => '12:00:00',
                'duration' => 1_000,
                'createdAt' => '2026-03-01T10:00:00',
                'scheduledFor' => null,
            ],
            'Invalid value',
            'createdAt',
        ];
        yield 'duration must be integer microseconds' => [
            Booking::class,
            [
                'date' => '2026-03-28',
                'time' => '12:00:00',
                'duration' => '30 minutes',
                'createdAt' => '2026-03-01T10:00:00Z',
                'scheduledFor' => null,
            ],
            'expected int',
            'duration',
        ];
        yield 'collection element' => [EmailList::class, ['a@example.test', 123], 'expected string', '[1]'];
        yield 'nested nullable collection element' => [
            MaybeAddressList::class,
            ['addresses' => ['primary' => ['address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000]]]],
            'expected string',
            'payload.addresses[primary].address.zip',
            true,
        ];
        yield 'nested object' => [
            User::class,
            [
                'username' => 'bob',
                'address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000],
            ],
            'expected string',
            'address.zip',
        ];
        yield 'deep object' => [
            DeepNest::class,
            [
                'user' => ['username' => 'deep', 'address' => ['street' => 'Galaxy', 'city' => 'Cosmos', 'zip' => 42]],
                'emails' => ['deep@example.test'],
            ],
            'expected string',
            'user.address.zip',
        ];
        yield 'union with caller context' => [
            MultiUnion::class,
            ['value' => ['invalid']],
            'does not match any type',
            'payload.value',
            true,
        ];
        yield 'wrong type in a string, array and null union' => [
            StringArrayUnion::class,
            ['value' => false],
            'does not match any type',
            'payload.value',
            true,
        ];
        yield 'invalid element of a collection in a union' => [
            StringAddressCollectionUnion::class,
            ['value' => ['home' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000]]],
            'expected string',
            'payload.value[home].zip',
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
            'payload.email',
            true,
        ];
    }

    public function test_error_collection_includes_constructor_and_stored_fields_and_is_scoped_to_one_call(): void
    {
        $normalizer = $this->normalizer();
        $context = new DenormalizationContext(collectErrors: true);
        $data = ['promoted' => 42, 'address' => false];
        try {
            $normalizer->fromScalar($data, PromotedAndNonPromoted::class, $context);
            self::fail('Expected mapping errors.');
        } catch (DenormalizationException $error) {
            self::assertSame(
                ['promoted', 'nonPromoted', 'address'],
                array_map(static fn($e) => (string) $e->path, $error->errors()),
            );
        }

        $valid = ['promoted' => 'ok', 'nonPromoted' => 'stored'];
        self::assertSame(
            'stored',
            $normalizer->fromScalar($valid, PromotedAndNonPromoted::class, $context)->nonPromoted,
        );

        try {
            $normalizer->fromScalar($data, PromotedAndNonPromoted::class);
            self::fail('Expected the first mapping error.');
        } catch (DenormalizationException $error) {
            self::assertSame([$error], $error->errors());
            self::assertSame('promoted', (string) $error->path);
        }
    }

    public function test_paths_keep_existing_segments_and_render_runtime_variables(): void
    {
        $root = Path::new();
        $path = $root->add('foo', 'bar', 42);

        static::assertSame('', (string) $root);
        static::assertSame('foo.bar[42]', (string) $path);
        static::assertSame("['foo', 'bar', 42, \$k]", $path->toArrayString(['$k']));
        static::assertSame("'foo', 'bar', 42", $path->toList());
        static::assertSame("['foo']['bar'][42][\$k]", $path->addVariable('$k')->toArrayAccess());
        static::assertSame('$k', (string) Path::var('$k'));
        static::assertSame('$k', (string) Path::var('k'));
    }
}
