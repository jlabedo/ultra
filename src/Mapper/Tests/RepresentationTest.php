<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\MaxUuid;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV1;
use Symfony\Component\Uid\UuidV3;
use Symfony\Component\Uid\UuidV4;
use Symfony\Component\Uid\UuidV5;
use Symfony\Component\Uid\UuidV6;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Uid\UuidV8;
use Ultra\Mapper\Tests\Fixtures\Address;
use Ultra\Mapper\Tests\Fixtures\AddressArrayUnion;
use Ultra\Mapper\Tests\Fixtures\AddressKeys;
use Ultra\Mapper\Tests\Fixtures\ArrayOfArrayOfObject;
use Ultra\Mapper\Tests\Fixtures\ArrayOfArrays;
use Ultra\Mapper\Tests\Fixtures\Booking;
use Ultra\Mapper\Tests\Fixtures\Complex;
use Ultra\Mapper\Tests\Fixtures\Customer;
use Ultra\Mapper\Tests\Fixtures\DeepNest;
use Ultra\Mapper\Tests\Fixtures\Email;
use Ultra\Mapper\Tests\Fixtures\EmailList;
use Ultra\Mapper\Tests\Fixtures\EnumHolder;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\FormattedDates;
use Ultra\Mapper\Tests\Fixtures\HookedEmail;
use Ultra\Mapper\Tests\Fixtures\HookedSlot;
use Ultra\Mapper\Tests\Fixtures\InnerValue;
use Ultra\Mapper\Tests\Fixtures\Key;
use Ultra\Mapper\Tests\Fixtures\MaybeAddress;
use Ultra\Mapper\Tests\Fixtures\MaybeAddressList;
use Ultra\Mapper\Tests\Fixtures\MaybeEmail;
use Ultra\Mapper\Tests\Fixtures\Measurements;
use Ultra\Mapper\Tests\Fixtures\MultiUnion;
use Ultra\Mapper\Tests\Fixtures\MutableTemporalValue;
use Ultra\Mapper\Tests\Fixtures\NullableRecordWithDefaults;
use Ultra\Mapper\Tests\Fixtures\NullableUuidShape;
use Ultra\Mapper\Tests\Fixtures\OuterValue;
use Ultra\Mapper\Tests\Fixtures\PromotedAndNonPromoted;
use Ultra\Mapper\Tests\Fixtures\RecordUnionWithDefaults;
use Ultra\Mapper\Tests\Fixtures\RecordWithDefaults;
use Ultra\Mapper\Tests\Fixtures\RecordWithMessage;
use Ultra\Mapper\Tests\Fixtures\RecordWithNullableArgument;
use Ultra\Mapper\Tests\Fixtures\RuntimeFormattedDate;
use Ultra\Mapper\Tests\Fixtures\RuntimeFormattedDates;
use Ultra\Mapper\Tests\Fixtures\Status;
use Ultra\Mapper\Tests\Fixtures\StringAddressCollectionUnion;
use Ultra\Mapper\Tests\Fixtures\StringArrayUnion;
use Ultra\Mapper\Tests\Fixtures\TemporalValue;
use Ultra\Mapper\Tests\Fixtures\User;
use Ultra\Mapper\Tests\Fixtures\UuidList;
use Ultra\Mapper\Tests\Fixtures\UuidListRecord;
use Ultra\Mapper\Tests\Fixtures\UuidListRecords;
use Ultra\Mapper\Tests\Fixtures\UuidRecord;
use Ultra\Mapper\Tests\Fixtures\VariadicRecordWithDefaults;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainDateTime;
use Ultra\Time\PlainTime;
use Ultra\Time\ZonedDateTime;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
final class RepresentationTest extends MapperTestCase
{
    #[DataProvider('representations')]
    public function test_representations_preserve_values_in_both_directions(object $object, mixed $representation): void
    {
        $normalizer = $this->normalizer();

        static::assertSame($representation, $normalizer->toScalar($object));
        static::assertEquals($object, $normalizer->fromScalar($representation, $object::class));
    }

    public function test_integers_widen_to_floats_only_when_no_integer_branch_exists(): void
    {
        $value = $this->normalizer()->fromScalar([
            'average' => 0,
            'samples' => [-1, 1.5],
            'reading' => 2,
        ], Measurements::class);

        self::assertSame(0.0, $value->average);
        self::assertSame([-1.0, 1.5], $value->samples);
        self::assertSame(2, $value->reading);
    }

    public function test_date_format_configures_only_normalization(): void
    {
        $normalizer = $this->normalizer();
        $instant = '2024-06-01T12:34:56.654321+02:00';
        $dates = new FormattedDates(
            new \DateTime($instant),
            new \DateTimeImmutable($instant),
            new \DateTimeImmutable($instant),
        );
        $fallback = [
            'fixed' => '01/06/2024 12:34:56.654321+02:00',
            'configurable' => '2024/06/01 12:34:56.654321+02:00',
            'plain' => $instant,
        ];
        $override = array_replace($fallback, [
            'configurable' => '06.01.2024 12:34:56.654321+02:00',
            'plain' => '01-06-2024',
        ]);
        $context = ['configurable_format' => 'm.d.Y H:i:s.uP', 'datetime_format' => 'd-m-Y'];

        static::assertSame($override, $normalizer->toScalar($dates, $context));
        static::assertSame($fallback, $normalizer->toScalar($dates));
        $configured = $this->normalizer(['configurable_format' => 'm-d-Y', 'datetime_format' => 'Y/m/d']);
        static::assertSame(
            array_replace($fallback, [
                'configurable' => '06-01-2024',
                'plain' => '2024/06/01',
            ]),
            $configured->toScalar($dates),
        );
        static::assertSame($override, $configured->toScalar($dates, $context));
        $postgres = '2024-06-01 12:34:56.654321+02';
        static::assertEquals($dates, $normalizer->fromScalar([
            'fixed' => $postgres,
            'configurable' => $postgres,
            'plain' => $postgres,
        ], FormattedDates::class));
    }

    public function test_unannotated_root_dates_use_the_defaults_of_each_mapper(): void
    {
        $standard = $this->normalizer();
        $configured = $this->normalizer(['datetime_format' => 'Y-m-d']);
        $date = new \DateTimeImmutable('2024-06-01T12:34:56.654321+02:00');

        static::assertSame('2024-06-01T12:34:56.654321+02:00', $standard->toScalar($date));
        static::assertSame('01/06/2024', $standard->toScalar($date, ['datetime_format' => 'd/m/Y']));
        static::assertSame('06.01.2024', $configured->toScalar($date, ['datetime_format' => 'm.d.Y']));
        static::assertSame('2024-06-01', $configured->toScalar($date));
    }

    public function test_ultra_time_uses_only_the_per_call_datetime_format(): void
    {
        $normalizer = $this->normalizer(['datetime_format' => 'Y']);
        $instant = Instant::parse('2026-06-15T14:30:00.123456+02:00');
        $zoned = $instant->in('Europe/Paris');
        $context = ['datetime_format' => 'H:i:s.u P'];

        static::assertSame('12:30:00.123456 +00:00', $normalizer->toScalar($instant, $context));
        static::assertSame('14:30:00.123456 +02:00', $normalizer->toScalar($zoned, $context));
        static::assertSame((string) $instant, $normalizer->toScalar($instant));
        static::assertSame((string) $zoned, $normalizer->toScalar($zoned));
    }

    public function test_normalization_context_supplies_the_format_to_dates_in_nested_objects(): void
    {
        $normalizer = $this->normalizer(['date_format' => 'Y-m-d']);
        $dates = new RuntimeFormattedDates(
            [
                'start' => new RuntimeFormattedDate(new \DateTimeImmutable('2024-06-01 00:00:00')),
                'end' => new RuntimeFormattedDate(null),
            ],
            new RuntimeFormattedDates(['other' => new RuntimeFormattedDate(new \DateTimeImmutable('2024-07-02'))]),
        );
        $data = [
            'dates' => ['start' => ['date' => '01/06/2024'], 'end' => ['date' => null]],
            'nested' => ['dates' => ['other' => ['date' => '02/07/2024']], 'nested' => null],
        ];
        $context = ['date_format' => 'd/m/Y'];

        static::assertSame($data, $normalizer->toScalar($dates, $context));
        static::assertSame(['date' => '2024-06-01'], $normalizer->toScalar($dates->dates['start']));
    }

    #[DataProvider('postgresDates')]
    public function test_denormalization_accepts_postgres_dates_without_an_attribute(
        string $input,
        \DateTimeImmutable $expected,
    ): void {
        $record = $this->normalizer()->fromScalar(['date' => $input], TemporalValue::class);

        static::assertInstanceOf(\DateTimeImmutable::class, $record->date);
        static::assertSame($expected->format('Y-m-d\TH:i:s.uP'), $record->date->format('Y-m-d\TH:i:s.uP'));
    }

    /** @return iterable<string, array{string, \DateTimeImmutable}> */
    public static function postgresDates(): iterable
    {
        yield 'date' => ['2024-06-01', new \DateTimeImmutable('2024-06-01T00:00:00')];
        yield 'timestamp without time zone' => [
            '2024-06-01 12:34:56.12',
            new \DateTimeImmutable('2024-06-01T12:34:56.120000'),
        ];
        yield 'timestamp with time zone and no fractional seconds' => [
            '2024-06-01 12:34:56+02',
            new \DateTimeImmutable('2024-06-01T12:34:56+02:00'),
        ];
    }

    public function test_nullable_array_shapes_are_rejected_during_normalization(): void
    {
        $object = new NullableUuidShape([
            'uuid' => new UuidV4('12345678-1234-4234-8234-123456789abc'),
            'label' => 'primary',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->normalizer()->toScalar($object);
    }

    public function test_unions_with_indistinguishable_array_branches_are_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot distinguish the branches');

        $this->normalizer()->toScalar(new AddressArrayUnion(new Address('Main', 'Paris', '75000')));
    }

    public function test_missing_properties_use_php_defaults(): void
    {
        $normalizer = $this->normalizer();
        $data = ['id' => 42, 'region' => 'CA'];
        $record = $normalizer->fromScalar($data, RecordWithDefaults::class);

        static::assertEquals(new RecordWithDefaults(42, region: 'CA'), $record);
        static::assertNotSame($record->address, $normalizer->fromScalar($data, RecordWithDefaults::class)->address);
    }

    public function test_present_properties_override_default_values_including_with_null(): void
    {
        $record = new RecordWithDefaults(42, name: null);
        $record->label = null;
        $record->addresses = [new Address('Secondary', 'Paris', '75001')];

        static::assertEquals($record, $this->normalizer()->fromScalar([
            'id' => 42,
            'name' => null,
            'label' => null,
            'addresses' => [['street' => 'Secondary', 'city' => 'Paris', 'zip' => '75001']],
        ], RecordWithDefaults::class));
    }

    public function test_missing_nullable_constructor_argument_is_passed_as_null(): void
    {
        static::assertEquals(
            new RecordWithNullableArgument(null, 42, false),
            $this->normalizer()->fromScalar(['id' => 42, 'active' => false], RecordWithNullableArgument::class),
        );
    }

    public function test_missing_nullable_constructor_argument_is_accepted_in_a_union(): void
    {
        static::assertEquals(
            new MaybeAddressList(['present' => new MaybeAddress(null), 'absent' => null]),
            $this->normalizer()->fromScalar([
                'addresses' => ['present' => [], 'absent' => null],
            ], MaybeAddressList::class),
        );
    }

    public function test_union_accepts_an_object_with_omitted_defaulted_properties(): void
    {
        static::assertEquals(
            new NullableRecordWithDefaults(new RecordWithDefaults(42)),
            $this->normalizer()->fromScalar(['record' => ['id' => 42]], NullableRecordWithDefaults::class),
        );
    }

    public function test_an_object_with_defaults_does_not_hide_another_union_branch(): void
    {
        $normalizer = $this->normalizer();
        static::assertEquals(
            new RecordUnionWithDefaults(new RecordWithMessage(42, 'hello')),
            $normalizer->fromScalar(['record' => ['id' => 42, 'message' => 'hello']], RecordUnionWithDefaults::class),
        );
        static::assertEquals(
            new RecordUnionWithDefaults(new RecordWithDefaults(42)),
            $normalizer->fromScalar(['record' => ['id' => 42]], RecordUnionWithDefaults::class),
        );
    }

    public function test_variadic_arguments_keep_their_positions_when_a_default_is_used(): void
    {
        $normalizer = $this->normalizer();
        static::assertEquals(
            new VariadicRecordWithDefaults('EU', 'main'),
            $normalizer->fromScalar(['label' => 'main'], VariadicRecordWithDefaults::class),
        );
        static::assertEquals(
            new VariadicRecordWithDefaults('CA', 'main'),
            $normalizer->fromScalar(['region' => 'CA', 'label' => 'main'], VariadicRecordWithDefaults::class),
        );
    }

    /** @return iterable<string, array{object, mixed}> */
    public static function representations(): iterable
    {
        yield 'scalar properties' => [new Foo(42, 'bar'), ['id' => 42, 'name' => 'bar']];
        yield 'nested value' => [
            new Customer('Alice', new Email('alice@example.test'), '123'),
            [
                'name' => 'Alice',
                'email' => 'alice@example.test',
                'phone' => '123',
            ],
        ];
        yield 'nullable value present' => [new MaybeEmail(new Email('a@example.test')), ['email' => 'a@example.test']];
        yield 'nullable value absent' => [new MaybeEmail(null), ['email' => null]];
        $address = new Address('Main', 'Paris', '75000');
        $addressData = ['street' => 'Main', 'city' => 'Paris', 'zip' => '75000'];
        yield 'nullable object present' => [new MaybeAddress($address), ['address' => $addressData]];
        yield 'nullable object absent' => [new MaybeAddress(null), ['address' => null]];
        yield 'nullable objects in a keyed collection' => [
            new MaybeAddressList(['primary' => new MaybeAddress($address), 7 => new MaybeAddress(null), 9 => null]),
            ['addresses' => ['primary' => ['address' => $addressData], 7 => ['address' => null], 9 => null]],
        ];
        yield 'union object' => [new MultiUnion(new Email('a@example.test')), ['value' => 'a@example.test']];
        yield 'union scalar' => [new MultiUnion(42), ['value' => 42]];
        yield 'union null' => [new MultiUnion(null), ['value' => null]];
        yield 'string in an array union' => [new StringArrayUnion('hello'), ['value' => 'hello']];
        yield 'array with keys in a scalar union' => [
            new StringArrayUnion(['name' => 'Ada', 7 => ['count' => 2]]),
            ['value' => ['name' => 'Ada', 7 => ['count' => 2]]],
        ];
        yield 'empty array in a scalar union' => [new StringArrayUnion([]), ['value' => []]];
        yield 'null in an array union' => [new StringArrayUnion(null), ['value' => null]];
        yield 'typed collection in a scalar union' => [
            new StringAddressCollectionUnion(['home' => $address]),
            ['value' => ['home' => $addressData]],
        ];
        yield 'value collection preserves keys' => [
            new EmailList(['work' => new Email('a@example.test'), 7 => new Email('b@example.test')]),
            [
                'work' => 'a@example.test',
                7 => 'b@example.test',
            ],
        ];
        yield 'nested values and objects' => [
            new DeepNest(
                new User('deep', new Address('42 Galaxy Way', 'Cosmos', '424242')),
                new EmailList([new Email('deep@example.test')]),
            ),
            [
                'user' => [
                    'username' => 'deep',
                    'address' => ['street' => '42 Galaxy Way', 'city' => 'Cosmos', 'zip' => '424242'],
                ],
                'emails' => ['deep@example.test'],
            ],
        ];
        yield 'nested scalar collections' => [new ArrayOfArrays([[1, 2], [3]]), ['matrix' => [[1, 2], [3]]]];
        yield 'nested object collections' => [
            new ArrayOfArrayOfObject([[new Address('A', 'C', 'Z')], [new Address('B', 'D', 'Y')]]),
            [
                'matrix' => [
                    [['street' => 'A', 'city' => 'C', 'zip' => 'Z']],
                    [['street' => 'B', 'city' => 'D', 'zip' => 'Y']],
                ],
            ],
        ];
        yield 'date and native scalar types' => [
            new Complex(
                'Alice',
                30,
                99.5,
                true,
                new Address('Main', 'Paris', '75000'),
                [1, 2],
                new \DateTimeImmutable('2024-06-01T12:34:56.123456+02:00'),
            ),
            [
                'name' => 'Alice',
                'age' => 30,
                'score' => 99.5,
                'active' => true,
                'address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => '75000'],
                'tags' => [1, 2],
                'createdAt' => '2024-06-01T12:34:56.123456+02:00',
            ],
        ];
        yield 'mutable date' => [
            new MutableTemporalValue(new \DateTime('2024-06-01T12:34:56.654321+02:00')),
            ['date' => '2024-06-01T12:34:56.654321+02:00'],
        ];
        yield 'date interface' => [
            new TemporalValue(new \DateTimeImmutable('2024-06-01T12:34:56.654321-03:00')),
            ['date' => '2024-06-01T12:34:56.654321-03:00'],
        ];
        yield 'nullable date absent' => [new TemporalValue(null), ['date' => null]];
        yield 'null date with a context format' => [new RuntimeFormattedDate(null), ['date' => null]];
        foreach ([
            Uuid::class => 0,
            UuidV1::class => 1,
            UuidV3::class => 3,
            UuidV4::class => 4,
            UuidV5::class => 5,
            UuidV6::class => 6,
            UuidV7::class => 7,
            UuidV8::class => 8,
        ] as $class => $version) {
            $uuid = "12345678-1234-{$version}234-8234-123456789abc";
            yield $class => [new $class(strtoupper($uuid)), $uuid];
        }
        yield 'nil UUID' => [new NilUuid(), '00000000-0000-0000-0000-000000000000'];
        yield 'max UUID' => [new MaxUuid(), 'ffffffff-ffff-ffff-ffff-ffffffffffff'];
        $uuid = new UuidV4('12345678-1234-4234-8234-123456789abc');
        yield 'UUID properties and nullable UUID present' => [
            new UuidRecord($uuid, $uuid),
            ['id' => '12345678-1234-4234-8234-123456789abc', 'optional' => '12345678-1234-4234-8234-123456789abc'],
        ];
        yield 'nullable UUID absent' => [
            new UuidRecord($uuid),
            ['id' => '12345678-1234-4234-8234-123456789abc', 'optional' => null],
        ];
        yield 'UUID collection preserves keys' => [
            new UuidList(['primary' => $uuid, 7 => new NilUuid()]),
            ['primary' => '12345678-1234-4234-8234-123456789abc', 7 => '00000000-0000-0000-0000-000000000000'],
        ];
        $ids = [$uuid, new UuidV7('12345678-1234-7234-8234-123456789abc')];
        $idsData = ['12345678-1234-4234-8234-123456789abc', '12345678-1234-7234-8234-123456789abc'];
        yield 'nullable UUID list with elements' => [new UuidListRecord($ids), ['ids' => $idsData]];
        yield 'nullable UUID list empty' => [new UuidListRecord([]), ['ids' => []]];
        yield 'nullable UUID list null' => [new UuidListRecord(), ['ids' => null]];
        yield 'nullable UUID lists inside a keyed collection' => [
            new UuidListRecords([
                'populated' => new UuidListRecord($ids),
                'empty' => new UuidListRecord([]),
                'historical' => new UuidListRecord(),
            ]),
            [
                'records' => [
                    'populated' => ['ids' => $idsData],
                    'empty' => ['ids' => []],
                    'historical' => ['ids' => null],
                ],
            ],
        ];
        yield 'local date and time' => [
            PlainDateTime::parse('2026-03-29 02:30:00.123'),
            '2026-03-29T02:30:00.123000',
        ];
        yield 'standalone instant' => [Instant::parse('2026-06-15T14:30:00+02:00'), '2026-06-15T12:30:00Z'];
        $date = new PlainDate(2026, 10, 25);
        $time = new PlainTime(2, 30);
        $duration = Duration::minutes(30);
        $createdAt = Instant::parse('2026-06-15T12:30:00.123456Z');
        $fields = [
            'date' => '2026-10-25',
            'time' => '02:30:00',
            'duration' => 1_800_000_000,
            'createdAt' => '2026-06-15T12:30:00.123456Z',
        ];
        $scheduledFor = '2026-10-25T02:30:00+01:00[Europe/Paris]';
        yield 'booking with an explicit occurrence of a repeated hour' => [
            new Booking($date, $time, $duration, $createdAt, ZonedDateTime::parse($scheduledFor)),
            $fields + ['scheduledFor' => $scheduledFor],
        ];
        yield 'booking without a schedule' => [
            new Booking($date, $time, $duration, $createdAt, null),
            $fields + ['scheduledFor' => null],
        ];
        yield 'nested AsValue wrappers' => [new OuterValue(new InnerValue(42)), 42];
        yield 'generic value wrappers keep their scalar representation' => [
            new AddressKeys(new Key('a'), new Key('b'), [new Key('c')]),
            ['primary' => 'a', 'previous' => 'b', 'others' => ['c']],
        ];
        yield 'backed enum and nullable enum absent' => [
            new EnumHolder(Status::ACTIVE),
            ['status' => 'active', 'nullableStatus' => null],
        ];
        yield 'nullable enum present' => [
            new EnumHolder(Status::ACTIVE, Status::INACTIVE),
            ['status' => 'active', 'nullableStatus' => 'inactive'],
        ];
        $properties = new PromotedAndNonPromoted('foo');
        $properties->nonPromoted = 'bar';
        yield 'constructor and nullable non-promoted property absent' => [
            $properties,
            ['nonPromoted' => 'bar', 'address' => null, 'promoted' => 'foo'],
        ];
        $withAddress = clone $properties;
        $withAddress->address = $address;
        yield 'constructor and nullable non-promoted property present' => [
            $withAddress,
            ['nonPromoted' => 'bar', 'address' => $addressData, 'promoted' => 'foo'],
        ];
        yield 'virtual properties are derived rather than persisted' => [
            new HookedSlot('2026-09-10 10:00', new HookedEmail('ada@example.test')),
            [
                'start' => '2026-09-10 10:00',
                'owner' => 'ada@example.test',
            ],
        ];
    }
}
